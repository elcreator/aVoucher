<?php

namespace Elcreator\aVoucher\Accounting;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aVoucher\Codes\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Approved treatment rules and the classification of each card. Both are append-only: a later
 * rule or classification applies from its own effective date and never rewrites an earlier one,
 * so what a movement was recorded under stays as it was.
 */
final class Treatments
{
    public const SOURCE_RULE = 'rule';
    public const SOURCE_MANAGER = 'manager';
    public const SOURCE_NONE = 'none';

    public function __construct(private Journal $journal)
    {
    }

    /**
     * Orders issuing against rule approval, until the caller's transaction ends: a card either sees the rule or is
     * committed before the approval looks for cards. Take it before any plain read of the transaction, which would
     * fix an older snapshot, and before any card lock. Issuing shares it, so issues never wait for each other.
     */
    public function lockRules(bool $toApprove): void
    {
        $locked = static function () use ($toApprove): bool {
            $query = DB::table('avoucher_treatment_lock')->where('id', 1);

            return ($toApprove ? $query->lockForUpdate() : $query->sharedLock())->first() !== null;
        };

        if (!$locked()) {
            // The migration adds the row; without it there would be nothing to lock.
            DB::table('avoucher_treatment_lock')->insertOrIgnore(['id' => 1]);
            $locked();
        }
    }

    /** A rule for cards of `entity` whose SKU matches `sku` (`*`, exact, or a prefix ending in `*`). */
    public function approve(string $entity, string $sku, string $treatment, string $effectiveFrom, string $reason, string $actor): object
    {
        if (!Treatment::valid($treatment)) {
            throw new \InvalidArgumentException('Unknown treatment.');
        }

        $row = [
            'uuid' => (string) Str::uuid(),
            'entity' => mb_substr($entity, 0, 64),
            'sku' => self::pattern($sku),
            'treatment' => $treatment,
            'effective_from' => self::day($effectiveFrom),
            'source' => self::SOURCE_MANAGER,
            'reason' => mb_substr($reason, 0, 191),
            'actor' => mb_substr($actor === '' ? Journal::SYSTEM : $actor, 0, 64),
            'created_at' => Carbon::now(),
        ];
        $id = DB::table('avoucher_treatment_rules')->insertGetId($row);
        $this->journal->record(null, 'treatment_rule', $row['actor'], ['rule' => $row['uuid'], 'treatment' => $treatment, 'reason' => $row['reason']]);

        return DB::table('avoucher_treatment_rules')->where('id', $id)->first();
    }

    /** @return list<object> newest first */
    public function rules(?string $entity = null, int $limit = 50, int $offset = 0): array
    {
        return DB::table('avoucher_treatment_rules')->when($entity !== null, static fn ($q) => $q->where('entity', $entity))
            ->orderByDesc('effective_from')->orderByDesc('id')->offset($offset)->limit($limit)->get()->all();
    }

    /**
     * The rule in force for a card issued on `day`: the most specific SKU pattern wins (an exact SKU
     * over a prefix over `*`, so an exception survives a later general rule), then the latest
     * effective date, then the latest approval.
     *
     * @param list<string> $skus the line's SKUs
     */
    public function rule(string $entity, array $skus, string $day): ?object
    {
        return self::winner(DB::table('avoucher_treatment_rules')->where('entity', $entity)->get()->all(), $skus, self::day($day));
    }

    /**
     * The cards of unknown treatment a rule decides, oldest first: issued from its first day on, and only where it
     * wins on the issue day, as for a new card. An SKU exception in force (even one that leaves the card unknown)
     * stays, and a card issued before SKUs were recorded matches only `*`.
     *
     * @param object $rule a row of avoucher_treatment_rules, or one not saved yet (without id: later than every saved one)
     * @return list<object{id: int, issued: string}>
     */
    public function undecided(object $rule): array
    {
        if ($rule->treatment === Treatment::UNKNOWN) {
            return [];
        }

        $id = (int) ($rule->id ?? PHP_INT_MAX);
        $rules = DB::table('avoucher_treatment_rules')->where('entity', $rule->entity)->where('id', '!=', $id)->get()->all();
        $rules[] = (object) (['id' => $id] + (array) $rule);
        $cards = self::unknownQuery(DB::table('avoucher_codes as c'))->where('c.type', 'gift_card')->where('c.issuer', $rule->entity)
            ->where('c.created_at', '>=', substr((string) $rule->effective_from, 0, 10))->orderBy('c.id')->get(['c.id', 'c.created_at']);
        $out = [];

        foreach ($cards->chunk(500) as $chunk) {
            $skus = $this->skusOf($chunk->pluck('id')->all());

            foreach ($chunk as $card) {
                $issued = Carbon::parse($card->created_at)->toDateString();

                if ((int) self::winner($rules, $skus[(int) $card->id] ?? [], $issued)?->id === $id) {
                    $out[] = (object) ['id' => (int) $card->id, 'issued' => $issued];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<object> $rules of one entity
     * @param list<string> $skus
     */
    private static function winner(array $rules, array $skus, string $day): ?object
    {
        $best = null;
        $bestKey = null;

        foreach ($rules as $rule) {
            $from = substr((string) $rule->effective_from, 0, 10);
            $specificity = $from <= $day ? self::specificity((string) $rule->sku, $skus) : null;

            if ($specificity === null) {
                continue;
            }

            $key = [$specificity, $from, (int) $rule->id];

            if ($bestKey === null || $key > $bestKey) {
                [$best, $bestKey] = [$rule, $key];
            }
        }

        return $best;
    }

    /** Classifies a new card by the rule in force, or as unknown for a manager to review; under {@see lockRules()}. */
    public function stampIssued(int $codeId, string $entity, array $skus, CarbonInterface $issuedAt): Classification
    {
        $day = $issuedAt->toDateString();
        $rule = $this->rule($entity, $skus, $day);
        $skus = array_values(array_unique(array_filter(array_map(static fn ($s) => mb_substr(strtoupper(trim((string) $s)), 0, 191), $skus), static fn (string $s) => $s !== '')));

        return $rule === null
            ? $this->insert($codeId, Treatment::UNKNOWN, $day, $entity, $skus, self::SOURCE_NONE, null, null, Journal::SYSTEM)
            : $this->insert($codeId, (string) $rule->treatment, $day, $entity, $skus, self::SOURCE_RULE, (string) $rule->uuid, (string) $rule->reason, Journal::SYSTEM);
    }

    /** A manager's classification of one card from `effectiveFrom` on. */
    public function classify(int $codeId, string $treatment, string $effectiveFrom, string $entity, string $reason, string $actor, ?string $ruleUuid = null): Classification
    {
        if (!in_array($treatment, Treatment::KNOWN, true)) {
            throw new \InvalidArgumentException('A card is classified with a known treatment.');
        }

        $source = $ruleUuid === null ? self::SOURCE_MANAGER : self::SOURCE_RULE;
        $classification = $this->insert($codeId, $treatment, self::day($effectiveFrom), $entity, $this->skus($codeId), $source, $ruleUuid, $reason, $actor);
        $this->journal->record($codeId, 'classified', $actor, ['classification' => $classification->uuid, 'treatment' => $treatment, 'reason' => mb_substr($reason, 0, 191)]);

        return $classification;
    }

    /** The classification in force on `day`; unknown when none applies yet. */
    public function at(int $codeId, string $day, ?string $entity = null): Classification
    {
        $row = DB::table('avoucher_card_treatments')->where('code_id', $codeId)->where('effective_from', '<=', self::day($day))
            ->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $row === null ? Classification::unknown($entity) : Classification::fromRow($row);
    }

    /**
     * What a movement recorded as unknown on `day` resolves to: the first known classification that covers
     * the day. A later one never changes it, as a consumer may have booked the movement under the first.
     */
    public function resolved(int $codeId, string $day, ?string $entity = null): Classification
    {
        $row = DB::table('avoucher_card_treatments')->where('code_id', $codeId)->where('treatment', '!=', Treatment::UNKNOWN)
            ->where('effective_from', '<=', self::day($day))->orderBy('id')->first();

        return $row === null ? Classification::unknown($entity) : Classification::fromRow($row);
    }

    /** The latest decision about the card, whatever its effective date; unknown when none was made. */
    public function latest(int $codeId, ?string $entity = null): Classification
    {
        $row = DB::table('avoucher_card_treatments')->where('code_id', $codeId)->orderByDesc('id')->first();

        return $row === null ? Classification::unknown($entity) : Classification::fromRow($row);
    }

    /** @return list<string> the SKUs of the line the card was issued for, all of which rules were matched against */
    public function skus(int $codeId): array
    {
        return $this->skusOf([$codeId])[$codeId] ?? [];
    }

    /**
     * @param list<int> $codeIds
     * @return array<int, list<string>> by card; a card without a recorded SKU is left out
     */
    private function skusOf(array $codeIds): array
    {
        $out = [];

        foreach (DB::table('avoucher_card_treatments')->whereIn('code_id', $codeIds)->whereNotNull('sku')->orderBy('id')->get(['code_id', 'sku', 'skus']) as $row) {
            $skus = $row->skus === null ? null : json_decode((string) $row->skus, true);
            $out[(int) $row->code_id] ??= is_array($skus) ? array_values(array_map('strval', $skus)) : [(string) $row->sku];
        }

        return $out;
    }

    /** @return list<array<string, string|null>> oldest first */
    public function history(int $codeId): array
    {
        return DB::table('avoucher_card_treatments')->where('code_id', $codeId)->orderBy('id')->get()
            ->map(static fn (object $row) => Classification::fromRow($row)->toArray())->all();
    }

    /** Whether no known treatment was ever recorded for the card. */
    public static function unknownQuery(\Illuminate\Database\Query\Builder $cards, string $codeColumn = 'c.id'): \Illuminate\Database\Query\Builder
    {
        return $cards->whereNotExists(static fn ($q) => $q->from('avoucher_card_treatments as t')
            ->whereColumn('t.code_id', $codeColumn)->where('t.treatment', '!=', Treatment::UNKNOWN));
    }

    public static function pattern(string $sku): string
    {
        $sku = strtoupper(trim($sku));

        return $sku === '' ? '*' : mb_substr($sku, 0, 191);
    }

    /** null when the pattern does not match any of the SKUs; else 0 (`*`), 1 (prefix) or 2 (exact). */
    public static function specificity(string $pattern, array $skus): ?int
    {
        if ($pattern === '*') {
            return 0;
        }

        foreach ($skus as $sku) {
            $sku = strtoupper(trim((string) $sku));

            if ($sku === '') {
                continue;
            }

            if ($sku === $pattern) {
                return 2;
            }

            if (str_ends_with($pattern, '*') && str_starts_with($sku, substr($pattern, 0, -1))) {
                return 1;
            }
        }

        return null;
    }

    public static function day(string $value): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1 || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            throw new \InvalidArgumentException('A day is YYYY-MM-DD.');
        }

        return $value;
    }

    /** @param list<string> $skus upper case, the first one shown as the card's SKU */
    private function insert(int $codeId, string $treatment, string $day, string $entity, array $skus, string $source, ?string $ruleUuid, ?string $reason, string $actor): Classification
    {
        $row = (object) [
            'uuid' => (string) Str::uuid(),
            'code_id' => $codeId,
            'treatment' => $treatment,
            'effective_from' => $day,
            'entity' => mb_substr($entity, 0, 64),
            'sku' => $skus[0] ?? null,
            'skus' => $skus === [] ? null : json_encode($skus, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'source' => $source,
            'rule_uuid' => $ruleUuid,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 191),
            'actor' => mb_substr($actor === '' ? Journal::SYSTEM : $actor, 0, 64),
            'created_at' => Carbon::now(),
        ];
        DB::table('avoucher_card_treatments')->insert((array) $row);

        return Classification::fromRow($row);
    }
}
