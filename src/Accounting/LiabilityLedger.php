<?php

namespace Elcreator\aVoucher\Accounting;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What each card owes its holder, as signed movements: one row per change, written in the
 * transaction of the change itself and unique by reference, so a retried capture, credit or
 * delivery finds its movement instead of adding another (no revenue or tax twice).
 *
 * Each movement keeps the classification and the account mapping in force when it was recorded.
 * Only a movement recorded as unknown is resolved again when read, by the card's later
 * classification and the mappings its `classification` movement kept.
 * Cards are named by their id (uuid) and `****-last4`, never by their code.
 */
final class LiabilityLedger
{
    /** @param array<string, array<string, array{account: string, tax_code: string|null}>> $mappings treatment => kind (or `*`) => mapping */
    public function __construct(private Treatments $treatments, private array $mappings = [])
    {
    }

    /**
     * Records a change of `amountMinor` (signed). The caller holds the card row lock.
     * `$balanceBeforeMinor` is the card's balance before the change: it opens the ledger of a card
     * issued before movements were kept.
     * `$dayZone` is for a change dated on a day of the card itself (its expiry): the zone `$at`, in whole seconds, is
     * given in; otherwise the site's. Both are kept, so a later change of the site's zone moves neither.
     *
     * @param array{redemption?: string|null, credit?: string|null, order_source?: string|null, order_local_id?: string|null} $links
     */
    public function record(int $codeId, string $kind, int $amountMinor, string $reference, int $balanceBeforeMinor, array $links = [], string $actor = Journal::SYSTEM, ?CarbonInterface $at = null, ?string $dayZone = null): ?object
    {
        if (!in_array($kind, Movement::ALL, true)) {
            throw new \InvalidArgumentException('Unknown movement kind.');
        }

        $reference = mb_substr($reference, 0, 191);

        if (($existing = DB::table('avoucher_liability_movements')->where('reference', $reference)->first()) !== null) {
            return $existing;
        }

        $card = $this->card($codeId);

        if ($card === null) {
            return null;
        }

        $at ??= Carbon::now();
        // A card issued in this transaction has nothing to lock yet; a locking read would only gap-lock other issues.
        $before = $kind === Movement::ISSUE ? $this->liability($codeId) : $this->owed($codeId);

        if ($before === null && $kind !== Movement::ISSUE) {
            $this->insert($card, Movement::OPENING, $balanceBeforeMinor, $balanceBeforeMinor, 'opening:' . $card->uuid, [], Journal::SYSTEM, $at, dayZone: $dayZone);
            $before = $balanceBeforeMinor;
        }

        if ($kind === Movement::REDEMPTION && $before < $balanceBeforeMinor) {
            // Released by an expiry, yet the holder spends it (the card was extended): owed again first.
            $last = (int) DB::table('avoucher_liability_movements')->where('code_id', $codeId)->max('id');
            $this->insert($card, Movement::REINSTATEMENT, $balanceBeforeMinor - $before, $balanceBeforeMinor, 'reinstatement:' . $card->uuid . ':' . $last, [], Journal::SYSTEM, $at);
            $before = $balanceBeforeMinor;
        }

        return $this->insert($card, $kind, $amountMinor, (int) $before + $amountMinor, $reference, $links, $actor, $at, dayZone: $dayZone);
    }

    /** Releases everything the card still owes (void, refund of its sale, expiry); null when it owes nothing. */
    public function release(int $codeId, string $kind, string $reference, int $balanceMinor, string $actor = Journal::SYSTEM, ?CarbonInterface $at = null, array $links = [], ?string $dayZone = null): ?object
    {
        if (($existing = DB::table('avoucher_liability_movements')->where('reference', mb_substr($reference, 0, 191))->first()) !== null) {
            return $existing;
        }

        $owed = $this->owed($codeId) ?? $balanceMinor;

        return $owed > 0 ? $this->record($codeId, $kind, -$owed, $reference, $balanceMinor, $links, $actor, $at, $dayZone) : null;
    }

    /**
     * Records that a card with movements was classified: no amount, so a consumer reading by cursor
     * sees the decision. It keeps the mappings of the treatment for every kind, which its earlier
     * movements recorded as unknown are read with. Nothing for a card without movements.
     */
    public function classified(int $codeId, Classification $classification, string $actor): ?object
    {
        $liability = $this->owed($codeId);
        $card = $this->card($codeId);

        if ($liability === null || $card === null || !$classification->known()) {
            return null;
        }

        $reference = 'classification:' . $classification->uuid;

        return DB::table('avoucher_liability_movements')->where('reference', $reference)->first()
            ?? $this->insert($card, Movement::CLASSIFICATION, 0, $liability, $reference, [], $actor, Carbon::now(), $classification);
    }

    /** What the card owes after its last movement; null when it has none. */
    public function liability(int $codeId): ?int
    {
        $value = DB::table('avoucher_liability_movements')->where('code_id', $codeId)->orderByDesc('id')->value('liability_minor');

        return $value === null ? null : (int) $value;
    }

    /** What the card owes, for a writer holding its lock: a locking read, as the transaction's snapshot may predate the lock. */
    public function owed(int $codeId): ?int
    {
        $value = DB::table('avoucher_liability_movements')->where('code_id', $codeId)->orderByDesc('id')->lockForUpdate()->value('liability_minor');

        return $value === null ? null : (int) $value;
    }

    /** @return list<array<string, mixed>> oldest first */
    public function forCard(int $codeId, int $limit = 100): array
    {
        $rows = DB::table('avoucher_liability_movements')->where('code_id', $codeId)->orderByDesc('id')->limit($limit)->get()->all();

        return array_map(fn (object $row) => $this->payload($row), array_reverse($rows));
    }

    /**
     * Every movement of a card (its id, a uuid), oldest first, a page at a time: pass `next` back as `after`
     * until a page comes back empty. For a consumer re-reading a card after its `classification` movement.
     *
     * @return array{movements: list<array<string, mixed>>, next: int}
     */
    public function history(string $cardUuid, int $after = 0, int $limit = 100): array
    {
        $codeId = DB::table('avoucher_codes')->where('uuid', strtolower($cardUuid))->value('id');
        // A card's movements are written under its row lock, so ids grow in commit order within one card.
        $rows = $codeId === null ? [] : DB::table('avoucher_liability_movements')->where('code_id', (int) $codeId)->where('id', '>', $after)
            ->orderBy('id')->limit(max(1, min($limit, 500)))->get()->all();

        return ['movements' => array_map(fn (object $row) => $this->payload($row), $rows), 'next' => $rows === [] ? $after : (int) end($rows)->id];
    }

    /**
     * Movements after `afterSequence`, for an accounting consumer that keeps its own cursor (`sequence`).
     * Call it outside a transaction: it first numbers the movements committed since the last call.
     *
     * @return array{movements: list<array<string, mixed>>, next: int}
     */
    public function since(int $afterSequence = 0, int $limit = 100, string $environment = 'live'): array
    {
        $this->sequence();
        $rows = DB::table('avoucher_liability_movements')->where('environment', $environment)->where('sequence', '>', $afterSequence)
            ->orderBy('sequence')->limit(max(1, min($limit, 500)))->get()->all();
        $movements = array_map(fn (object $row) => $this->payload($row), $rows);

        return ['movements' => $movements, 'next' => $rows === [] ? $afterSequence : (int) end($rows)->sequence];
    }

    /**
     * Numbers committed movements without a sequence, oldest id first, one reader at a time. Ids are
     * taken at insert but rows become visible at commit, so a lower id can commit after a higher one a
     * consumer has read; numbered only once visible, it lands after that consumer's cursor instead of behind it.
     *
     * @return int movements numbered
     */
    public function sequence(int $limit = 500): int
    {
        return DB::transaction(static function () use ($limit): int {
            // Locked first, so the rows below are read after any other numbering committed.
            $last = (int) DB::table('avoucher_liability_sequence')->where('id', 1)->lockForUpdate()->value('last');
            $ids = DB::table('avoucher_liability_movements')->whereNull('sequence')->orderBy('id')->limit($limit)->pluck('id')->all();

            $numbered = 0;

            foreach ($ids as $id) {
                // Never renumbers a row, even one a stale snapshot still shows without its sequence.
                $numbered += $changed = DB::table('avoucher_liability_movements')->where('id', $id)->whereNull('sequence')->update(['sequence' => $last + 1]);
                $last += $changed;
            }

            if ($numbered > 0) {
                DB::table('avoucher_liability_sequence')->where('id', 1)->update(['last' => $last]);
            }

            return $numbered;
        });
    }

    /** @return array<string, mixed> the movement as a consumer sees it, with a hash of exactly this content */
    public function payload(object $row): array
    {
        $treatment = (string) $row->treatment;
        $classification = $row->classification_uuid === null ? null : (string) $row->classification_uuid;
        $mapping = $row->mapping === null ? null : json_decode((string) $row->mapping, true);
        $resolvedLater = false;
        $mappingSource = $mapping === null ? null : 'recorded';

        if ($treatment === Treatment::UNKNOWN) {
            // Unknown is no decision: the first classification of the card that covers its day applies, and stays.
            $now = $this->treatments->resolved((int) $row->code_id, substr((string) $row->occurred_at, 0, 10), (string) $row->entity);

            if ($now->known()) {
                [$treatment, $classification, $resolvedLater] = [$now->treatment, $now->uuid, true];
                $kept = DB::table('avoucher_liability_movements')->where('reference', 'classification:' . $now->uuid)->value('mapping');
                $kept = $kept === null ? [] : (array) json_decode((string) $kept, true);
                $mapping = $kept[$row->kind] ?? $kept['*'] ?? null;
                $mappingSource = $mapping === null ? null : 'classification';
            }
        }

        $liability = (int) $row->liability_minor;
        $payload = [
            'id' => (string) $row->uuid,
            'sequence' => $row->sequence === null ? null : (int) $row->sequence,
            'reference' => (string) $row->reference,
            'kind' => (string) $row->kind,
            'partial' => $row->kind === Movement::REDEMPTION && $liability > 0,
            'card' => ['id' => (string) $row->card_uuid, 'mask' => (string) $row->card_mask],
            'entity' => (string) $row->entity,
            'environment' => (string) $row->environment,
            'amount_minor' => (int) $row->amount_minor,
            'liability_minor' => $liability,
            'currency' => (string) $row->currency,
            'treatment' => $treatment,
            'classification' => $classification,
            'classified_later' => $resolvedLater,
            'role' => Treatment::role($treatment, (string) $row->kind),
            'tax_point' => Treatment::taxPoint($treatment),
            'mapping' => $mapping,
            'mapping_source' => $mappingSource,
            'redemption' => $row->redemption_uuid === null ? null : (string) $row->redemption_uuid,
            'credit' => $row->credit_uuid === null ? null : (string) $row->credit_uuid,
            'order' => $row->order_local_id === null ? null : ['source' => (string) $row->order_source, 'id' => (string) $row->order_local_id],
            // Its date is the day it counts on.
            'occurred_at' => self::occurredAt($row),
        ];
        // The sequence is where the consumer read it, not content: a movement read before it was numbered hashes the same.
        $payload['payload_hash'] = hash('sha256', json_encode(array_diff_key($payload, ['sequence' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $payload;
    }

    /** Part of `payload_hash`: in the kept zone, with the fraction of the older column, which `occurred_ts` does not have. */
    private static function occurredAt(object $row): string
    {
        $zone = SiteZone::of($row);
        $wall = Carbon::parse($row->occurred_at, $zone);

        if (!isset($row->occurred_ts, $row->day_zone)) {
            return $wall->format('Y-m-d\TH:i:s.vP');
        }

        $at = Carbon::createFromTimestamp((int) $row->occurred_ts, $zone);
        // A server may have replaced the older column (see the ON UPDATE migration): then it is another time's fraction.
        $same = $at->format('Y-m-d H:i:s') === $wall->format('Y-m-d H:i:s');

        return $at->format('Y-m-d\TH:i:s.') . ($same ? $wall->format('v') : '000') . $at->format('P');
    }

    /** @return array{account: string, tax_code: string|null}|null the configured mapping; never one for an unknown treatment */
    public function mapping(string $treatment, string $kind): ?array
    {
        if (!in_array($treatment, Treatment::KNOWN, true)) {
            return null;
        }

        return $this->mappings[$treatment][$kind] ?? $this->mappings[$treatment]['*'] ?? null;
    }

    /**
     * Keeps only well-formed entries: an account (text) and an optional tax code, per known treatment and kind.
     *
     * @return array<string, array<string, array{account: string, tax_code: string|null}>>
     */
    public static function mappingsFromConfig(mixed $config): array
    {
        $out = [];

        foreach (is_array($config) ? $config : [] as $treatment => $kinds) {
            if (!in_array($treatment, Treatment::KNOWN, true) || !is_array($kinds)) {
                continue;
            }

            foreach ($kinds as $kind => $mapping) {
                $account = is_array($mapping) && is_scalar($mapping['account'] ?? null) ? trim((string) $mapping['account']) : '';

                if (($kind !== '*' && !in_array($kind, Movement::ALL, true)) || $account === '') {
                    continue;
                }

                $tax = is_scalar($mapping['tax_code'] ?? null) ? trim((string) $mapping['tax_code']) : '';
                $out[$treatment][$kind] = ['account' => mb_substr($account, 0, 64), 'tax_code' => $tax === '' ? null : mb_substr($tax, 0, 64)];
            }
        }

        return $out;
    }

    private function card(int $codeId): ?object
    {
        return DB::table('avoucher_codes as c')->join('avoucher_gift_cards as g', 'g.code_id', '=', 'c.id')->where('c.id', $codeId)
            ->select(['c.id', 'c.uuid', 'c.issuer', 'c.code_last4', 'c.day_zone_from', 'g.environment', 'g.currency'])->first();
    }

    private function insert(object $card, string $kind, int $amountMinor, int $liabilityMinor, string $reference, array $links, string $actor, CarbonInterface $at, ?Classification $classification = null, ?string $dayZone = null): object
    {
        $zone = $dayZone ?? SiteZone::name();
        $at = $at->copy()->setTimezone($zone);
        $classification ??= $this->treatments->at((int) $card->id, $at->toDateString(), (string) $card->issuer);
        // A classification movement keeps the mappings of every kind; any other one its own.
        $mapping = $kind === Movement::CLASSIFICATION ? ($this->mappings[$classification->treatment] ?? null) : $this->mapping($classification->treatment, $kind);
        $row = [
            'uuid' => (string) Str::uuid(),
            'reference' => $reference,
            'code_id' => (int) $card->id,
            'card_uuid' => (string) $card->uuid,
            'card_mask' => CodeVault::mask((string) $card->code_last4),
            'entity' => mb_substr((string) $card->issuer, 0, 64),
            'environment' => (string) $card->environment,
            'kind' => $kind,
            'amount_minor' => $amountMinor,
            'liability_minor' => $liabilityMinor,
            'currency' => (string) $card->currency,
            'treatment' => $classification->treatment,
            'classification_uuid' => $classification->uuid,
            'mapping' => $mapping === null ? null : json_encode($mapping, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'redemption_uuid' => $links['redemption'] ?? null,
            'credit_uuid' => $links['credit'] ?? null,
            'order_source' => isset($links['order_local_id']) ? mb_substr((string) ($links['order_source'] ?? ''), 0, 32) : null,
            'order_local_id' => isset($links['order_local_id']) ? mb_substr((string) $links['order_local_id'], 0, 64) : null,
            'actor' => mb_substr($actor === '' ? Journal::SYSTEM : $actor, 0, 64),
            'occurred_at' => $at, // the wall time of `day_zone`
            'occurred_ts' => $at->getTimestamp(),
            'day_zone' => $zone,
            'day_zone_from' => $dayZone === null ? SiteZone::RECORDED : $card->day_zone_from,
        ];
        $id = DB::table('avoucher_liability_movements')->insertGetId($row);

        return DB::table('avoucher_liability_movements')->where('id', $id)->first();
    }
}
