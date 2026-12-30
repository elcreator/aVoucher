<?php

namespace Elcreator\aVoucher\Redemption;

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Support\Lease;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The balance of gift cards: holds, captures and credits, in minor units.
 *
 * Every change is an atomic conditional UPDATE whose affected-row count decides who won:
 * a hold never exceeds `balance - held`, a debit never exceeds the balance, and a hold row
 * leaves `held` exactly once (captured, released or expired). This holds on any database,
 * also without row locks; inside transactions the card row is locked as well.
 */
final class GiftCardBalance
{
    public const HELD = 'held';
    public const CAPTURED = 'captured';
    public const RELEASED = 'released';
    public const EXPIRED = 'expired';

    private const RETRIES = 3;

    /** @param (\Closure(): ?FinanceRefunds)|null $finance asked when a card is credited; null records nothing in Finance */
    public function __construct(private Journal $journal, private LiabilityLedger $liabilities, private ?\Closure $finance = null)
    {
    }

    /**
     * Holds the whole available balance of the card for one checkout. The order total is not
     * final yet (delivery is added when the order is placed), so the capture takes what is due.
     *
     * @param object $code an `avoucher_codes` row of a gift card
     */
    public function hold(object $code, ?string $sessionHash, int $minutes): ?Hold
    {
        $codeId = (int) $code->id;
        $this->sweep($codeId);

        for ($attempt = 0; $attempt < self::RETRIES; $attempt++) {
            $card = DB::table('avoucher_gift_cards')->where('code_id', $codeId)->first();
            $available = $card === null ? 0 : (int) $card->balance_minor - (int) $card->held_minor;

            if ($available <= 0) {
                return null;
            }

            $uuid = (string) Str::uuid();
            $now = Carbon::now();
            $expires = $now->copy()->addMinutes($minutes);

            $held = DB::transaction(function () use ($codeId, $code, $card, $available, $uuid, $now, $expires, $sessionHash): bool {
                // Loses when another checkout held money since the read above; then read again.
                $won = DB::table('avoucher_gift_cards')->where('code_id', $codeId)
                    ->whereRaw('balance_minor - held_minor >= ?', [$available])
                    ->increment('held_minor', $available, ['updated_at' => $now]);

                if ($won !== 1) {
                    return false;
                }

                DB::table('avoucher_redemptions')->insert([
                    'uuid' => $uuid,
                    'code_id' => $codeId,
                    'issuer' => (string) $code->issuer,
                    'environment' => (string) $code->environment,
                    'status' => self::HELD,
                    'held_minor' => $available,
                    'currency' => (string) $card->currency,
                    'session_hash' => $sessionHash,
                    ...Lease::columns($expires),
                    ...SiteZone::event('created', $now),
                    'updated_at' => $now,
                ]);
                $this->journal->record($codeId, 'reserved', Journal::SYSTEM, ['redemption' => $uuid, 'amount_minor' => $available, 'currency' => (string) $card->currency]);

                return true;
            });

            if ($held) {
                return new Hold($uuid, $codeId, (string) $code->code_last4, $available, (string) $card->currency, (string) $code->environment,
                    (string) $code->issuer, $expires->toIso8601String());
            }
        }

        return null;
    }

    /** The hold row with its card's last 4 characters, or null. */
    public function find(string $uuid): ?object
    {
        return DB::table('avoucher_redemptions as r')
            ->join('avoucher_codes as c', 'c.id', '=', 'r.code_id')
            ->where('r.uuid', $uuid)
            ->select(['r.*', 'c.code_last4', 'c.status as code_status', 'c.expires_at as code_expires_at'])
            ->first();
    }

    /** Active holds among these ids for the session (expired ones are released first). */
    public function activeHolds(array $uuids, ?string $sessionHash): array
    {
        $holds = [];

        foreach ($uuids as $uuid) {
            $row = $this->find($uuid);

            if ($row === null || $row->status !== self::HELD || ($sessionHash !== null && $row->session_hash !== $sessionHash)) {
                continue;
            }

            if (Lease::over($row)) {
                $this->release($uuid, self::EXPIRED);
                continue;
            }

            $holds[] = $row;
        }

        return $holds;
    }

    /**
     * Ends a hold without paying: `released` (removed, cancelled, voided card) or `expired`.
     * Returns false when the hold had already left `held`.
     */
    public function release(string $uuid, string $status = self::RELEASED, ?string $sessionHash = null): bool
    {
        $row = DB::table('avoucher_redemptions')->where('uuid', $uuid)->first();

        if ($row === null || $row->status !== self::HELD || ($sessionHash !== null && $row->session_hash !== $sessionHash)) {
            return false;
        }

        return DB::transaction(function () use ($row, $status): bool {
            $now = Carbon::now();
            $flipped = DB::table('avoucher_redemptions')->where('id', $row->id)->where('status', self::HELD)
                ->update(['status' => $status, 'updated_at' => $now] + SiteZone::next($row, 'released', $now));

            if ($flipped !== 1) {
                return false;
            }

            DB::table('avoucher_gift_cards')->where('code_id', $row->code_id)->decrement('held_minor', (int) $row->held_minor, ['updated_at' => $now]);
            $this->journal->record((int) $row->code_id, $status, Journal::SYSTEM, ['redemption' => (string) $row->uuid, 'amount_minor' => (int) $row->held_minor]);

            return true;
        });
    }

    /** Expires holds past their time, of one card or (in batches) of all; returns how many. */
    public function sweep(?int $codeId = null, int $limit = 200): int
    {
        $rows = Lease::overdue(DB::table('avoucher_redemptions')->where('status', self::HELD)
            ->when($codeId !== null, static fn ($q) => $q->where('code_id', $codeId)), $limit);
        $expired = 0;

        foreach ($rows as $row) {
            $expired += $this->release((string) $row->uuid, self::EXPIRED) ? 1 : 0;
        }

        return $expired;
    }

    /**
     * Pays `dueMinor` (or the held amount when less) from the hold and releases the rest of it.
     * `$ledger` writes the shop's payment row inside the same transaction: if it throws, the
     * debit is rolled back and the hold stays, so a retry records the same reference.
     * Null when the hold is gone, foreign, expired, or its card was voided or expired meanwhile.
     *
     * @param \Closure(Capture): void|null $ledger
     */
    public function capture(string $uuid, int $dueMinor, ?string $sessionHash, string $orderSource, string $orderLocalId, string $kind, ?\Closure $ledger = null): ?Capture
    {
        $row = $this->find($uuid);

        if ($row === null || $row->status !== self::HELD || ($sessionHash !== null && $row->session_hash !== $sessionHash) || $dueMinor <= 0) {
            return null;
        }

        if (Lease::over($row)) {
            $this->release($uuid, self::EXPIRED);

            return null;
        }

        $code = DB::table('avoucher_codes')->where('id', $row->code_id)->first();

        if ($code === null || !CodeRepository::usable($code)) {
            $this->release($uuid);

            return null;
        }

        try {
            return DB::transaction(function () use ($row, $dueMinor, $orderSource, $orderLocalId, $kind, $ledger): Capture {
                $now = Carbon::now();
                $flipped = DB::table('avoucher_redemptions')->where('id', $row->id)->where('status', self::HELD)
                    ->update(['status' => self::CAPTURED, 'updated_at' => $now]);

                if ($flipped !== 1) {
                    throw new BalanceConflict();
                }

                $card = DB::table('avoucher_gift_cards')->where('code_id', $row->code_id)->lockForUpdate()->first();
                $amount = min((int) $row->held_minor, $dueMinor, (int) $card->balance_minor);

                // The debit: the balance must still cover it and the hold must still be counted.
                $debited = $amount > 0 ? DB::table('avoucher_gift_cards')->where('code_id', $row->code_id)
                    ->where('balance_minor', '>=', $amount)->where('held_minor', '>=', (int) $row->held_minor)
                    ->update([
                        'balance_minor' => DB::raw('balance_minor - ' . $amount),
                        'held_minor' => DB::raw('held_minor - ' . (int) $row->held_minor),
                        'updated_at' => $now,
                    ]) : 0;

                if ($debited !== 1) {
                    throw new BalanceConflict();
                }

                DB::table('avoucher_redemptions')->where('id', $row->id)->update([
                    'amount_minor' => $amount,
                    'order_source' => mb_substr($orderSource, 0, 32),
                    'order_local_id' => mb_substr($orderLocalId, 0, 64),
                    'ledger_kind' => $kind,
                    ...SiteZone::next($row, 'captured', $now),
                ]);

                $movement = $this->liabilities->record((int) $row->code_id, Movement::REDEMPTION, -$amount, 'redemption:' . $row->uuid, (int) $card->balance_minor,
                    ['redemption' => (string) $row->uuid, 'order_source' => $orderSource, 'order_local_id' => $orderLocalId], Journal::SYSTEM, $now);
                $capture = new Capture((string) $row->uuid, (int) $row->code_id, (string) $row->code_last4, $amount, (string) $row->currency,
                    (string) $row->environment, (string) $row->issuer, (int) $card->balance_minor - $amount, $kind,
                    $movement === null ? null : (string) $movement->treatment, $movement === null ? null : (string) $movement->uuid);
                $this->journal->record((int) $row->code_id, 'redeemed', Journal::SYSTEM, [
                    'redemption' => $capture->uuid, 'amount_minor' => $amount, 'currency' => $capture->currency,
                    'order_source' => $orderSource, 'order_local_id' => $orderLocalId, 'balance_minor' => $capture->balanceMinor,
                ]);

                if ($ledger !== null) {
                    $ledger($capture);
                }

                return $capture;
            });
        } catch (BalanceConflict) {
            return null;
        }
    }

    /**
     * Pays money of a captured redemption back onto its card, at most what is still unrefunded.
     * Idempotent by `reference`: a repeated call returns the first credit and changes nothing.
     * The refund of the payment in aFina Finance, then the shop's refund row (`$ledger`), are written inside the
     * same transaction; if either throws, nothing is credited. Consumers of Finance see `$reason`.
     *
     * @param int|null $amountMinor null for everything still unrefunded
     * @param \Closure(Credit): void|null $ledger
     */
    public function credit(string $redemptionUuid, ?int $amountMinor, string $reference, string $actor, string $reason = '', ?\Closure $ledger = null): ?Credit
    {
        $reference = mb_substr($reference, 0, 191);

        if (($existing = $this->creditByReference($reference, $redemptionUuid)) !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($redemptionUuid, $amountMinor, $reference, $actor, $reason, $ledger): ?Credit {
                $row = DB::table('avoucher_redemptions')->where('uuid', $redemptionUuid)->lockForUpdate()->first();

                if ($row === null || $row->status !== self::CAPTURED) {
                    return null;
                }

                $refundable = (int) $row->amount_minor - (int) $row->refunded_minor;
                $amount = $amountMinor === null ? $refundable : min($amountMinor, $refundable);

                if ($amount <= 0) {
                    return null;
                }

                $now = Carbon::now();
                // Loses against a concurrent credit of the same redemption, which then must be retried.
                $won = DB::table('avoucher_redemptions')->where('id', $row->id)->where('refunded_minor', (int) $row->refunded_minor)
                    ->update(['refunded_minor' => (int) $row->refunded_minor + $amount, 'updated_at' => $now]);

                if ($won !== 1) {
                    throw new BalanceConflict();
                }

                $card = DB::table('avoucher_gift_cards')->where('code_id', $row->code_id)->lockForUpdate()->first();
                DB::table('avoucher_gift_cards')->where('code_id', $row->code_id)->increment('balance_minor', $amount, ['updated_at' => $now]);
                $credit = new Credit((string) Str::uuid(), (string) $row->uuid, (int) $row->code_id, $amount, (string) $row->currency);
                $this->liabilities->record((int) $row->code_id, Movement::RESTORATION, $amount, 'credit:' . $credit->uuid, (int) $card->balance_minor,
                    ['redemption' => (string) $row->uuid, 'credit' => $credit->uuid, 'order_source' => $row->order_source, 'order_local_id' => $row->order_local_id], $actor, $now);
                DB::table('avoucher_credits')->insert([
                    'uuid' => $credit->uuid,
                    'redemption_id' => $row->id,
                    'code_id' => $row->code_id,
                    'amount_minor' => $amount,
                    'currency' => $row->currency,
                    'reference' => $reference,
                    'actor' => mb_substr($actor === '' ? Journal::SYSTEM : $actor, 0, 64),
                    'reason' => $reason === '' ? null : mb_substr($reason, 0, 191),
                    'created_at' => $now,
                ]);
                $this->journal->record((int) $row->code_id, 'credited', $actor, [
                    'redemption' => (string) $row->uuid, 'credit' => $credit->uuid, 'amount_minor' => $amount, 'currency' => (string) $row->currency,
                    'order_source' => $row->order_source, 'order_local_id' => $row->order_local_id, 'reason' => mb_substr($reason, 0, 191),
                ]);

                $credit = $this->finance === null ? $credit : (($this->finance)()?->record($row, $credit, $actor, $reason) ?? $credit);

                if ($ledger !== null) {
                    $ledger($credit);
                }

                return $credit;
            });
        } catch (BalanceConflict) {
            return null;
        } catch (QueryException $e) {
            // The same reference was credited concurrently; that credit stands.
            return $this->creditByReference($reference, $redemptionUuid) ?? throw $e;
        }
    }

    /**
     * Locks the cards one by one in ascending id, so callers that need several cards in one
     * transaction take them in the same order and never wait on each other in a cycle.
     *
     * @param list<int> $codeIds
     */
    public function lockCards(array $codeIds): void
    {
        $codeIds = array_values(array_unique(array_map('intval', $codeIds)));
        sort($codeIds);

        foreach ($codeIds as $codeId) {
            DB::table('avoucher_gift_cards')->where('code_id', $codeId)->lockForUpdate()->first();
        }
    }

    /** @return list<object> captured redemptions of an order, oldest first */
    public function capturedForOrder(string $orderSource, string $orderLocalId): array
    {
        return DB::table('avoucher_redemptions')->where('order_source', $orderSource)->where('order_local_id', $orderLocalId)
            ->where('status', self::CAPTURED)->orderBy('id')->get()->all();
    }

    private function creditByReference(string $reference, string $redemptionUuid): ?Credit
    {
        $row = DB::table('avoucher_credits as k')->join('avoucher_redemptions as r', 'r.id', '=', 'k.redemption_id')
            ->where('k.reference', $reference)->select(['k.*', 'r.uuid as redemption_uuid'])->first();

        if ($row === null) {
            return null;
        }

        if ($row->redemption_uuid !== $redemptionUuid) {
            throw new \InvalidArgumentException('The credit reference was used for another redemption.');
        }

        return new Credit((string) $row->uuid, $redemptionUuid, (int) $row->code_id, (int) $row->amount_minor, (string) $row->currency, true);
    }
}
