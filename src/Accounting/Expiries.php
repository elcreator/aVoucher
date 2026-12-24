<?php

namespace Elcreator\aVoucher\Accounting;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Codes\CodeMask;
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Releases what an expired card still owes with an `expiry` movement dated at the expiry: one card
 * at a time by a person (`manual`, the default), or every such card by the scheduled sweep
 * (`automatic`). The card keeps its balance either way: whether the holder may still spend it, and
 * how the expired amount is booked, follows local rules and the accountant (see docs/accounting.md).
 * Money credited onto an expired card later is owed again and waits for the next release.
 */
final class Expiries
{
    public const MANUAL = 'manual';
    public const AUTOMATIC = 'automatic';

    public function __construct(private LiabilityLedger $liabilities, private Journal $journal, private string $mode = self::MANUAL)
    {
    }

    /** Anything but `automatic` is manual, so a missing or mistyped setting releases nothing by itself. */
    public static function mode(mixed $config): string
    {
        return is_string($config) && strtolower(trim($config)) === self::AUTOMATIC ? self::AUTOMATIC : self::MANUAL;
    }

    public function automatic(): bool
    {
        return $this->mode === self::AUTOMATIC;
    }

    /**
     * Narrows a query over `avoucher_codes as c` joined with `avoucher_gift_cards as g` to active cards
     * past their expiry that still owe money, whatever the setting.
     */
    public static function owingQuery(Builder $query, ?CarbonInterface $now = null): Builder
    {
        // Built with the query builder, so table prefixes apply: owed is the last movement's liability, else the balance.
        $last = DB::table('avoucher_liability_movements as m')->select('m.liability_minor')->whereColumn('m.code_id', 'c.id')->orderByDesc('m.id')->limit(1);
        $moved = DB::table('avoucher_liability_movements as n')->whereColumn('n.code_id', 'c.id');

        return $query->where('c.type', CodeType::GIFT_CARD)->where('c.status', CodeStatus::ACTIVE)
            ->whereNotNull('c.expires_at')->where('c.expires_at', '<=', $now ?? Carbon::now())
            ->where(static fn ($q) => $q->where(static fn ($q) => $q->whereNotExists($moved)->where('g.balance_minor', '>', 0))
                ->orWhere($last, '>', 0));
    }

    /** @return int movements recorded; always 0 unless the setting is `automatic` */
    public function sweep(int $limit = 200, ?CarbonInterface $now = null): int
    {
        if (!$this->automatic()) {
            return 0;
        }

        $now ??= Carbon::now();
        $ids = self::owingQuery(DB::table('avoucher_codes as c')->join('avoucher_gift_cards as g', 'g.code_id', '=', 'c.id'), $now)
            ->orderBy('c.id')->limit($limit)->pluck('c.id')->all();
        $recorded = 0;

        foreach ($ids as $id) {
            $recorded += DB::transaction(function () use ($id, $now): int {
                [$card, $code] = $this->lock((int) $id);

                // Voided or extended since it was selected: nothing expires.
                return self::expired($code, $now) && $this->expire($card, $code, Journal::SYSTEM) !== null ? 1 : 0;
            });
        }

        return $recorded;
    }

    /**
     * What releasing the card would release now, for the person to confirm.
     *
     * @return array{card: string, code: string, owed_minor: int, currency: string, owed: string, expired_on: string}
     * @throws ExpiryRefused
     */
    public function quote(string $cardUuid): array
    {
        $codeId = $this->codeId($cardUuid);
        $card = DB::table('avoucher_gift_cards')->where('code_id', $codeId)->first();
        $code = DB::table('avoucher_codes')->where('id', $codeId)->first();
        $owed = $this->liabilities->liability($codeId) ?? (int) $card->balance_minor;
        self::check($code, $owed);

        return [
            'card' => (string) $code->uuid,
            'code' => CodeVault::mask((string) $code->code_last4),
            'owed_minor' => $owed,
            'currency' => (string) $card->currency,
            'owed' => self::money($owed, (string) $card->currency),
            'expired_on' => self::expiredOn($code),
        ];
    }

    /**
     * Releases one expired card for a person, once. `$confirmedMinor` and `$confirmedExpiredOn` are what that
     * person was shown: if the card owes another amount or expired on another day by now, nothing is released.
     *
     * @return object the movement
     * @throws ExpiryRefused
     */
    public function release(string $cardUuid, int $confirmedMinor, string $confirmedExpiredOn, string $actor, ?string $reason = null): object
    {
        // Looked up before the transaction: a plain read inside it would fix a snapshot older than the card lock.
        $codeId = $this->codeId($cardUuid);

        return DB::transaction(function () use ($codeId, $confirmedMinor, $confirmedExpiredOn, $actor, $reason): object {
            [$card, $code] = $this->lock($codeId);
            $owed = $this->liabilities->owed($codeId) ?? (int) $card->balance_minor;
            self::check($code, $owed);
            // The movement is dated at the expiry, so another day can put it in another accounting period.
            $expiredOn = self::expiredOn($code);

            if ($expiredOn !== $confirmedExpiredOn) {
                throw new ExpiryRefused(ExpiryRefused::CONFLICT, sprintf('The card %s expired on %s, not the confirmed %s; nothing was released. Confirm the day it expired on now.',
                    CodeVault::mask((string) $code->code_last4), $expiredOn, $confirmedExpiredOn));
            }

            if ($owed !== $confirmedMinor) {
                throw new ExpiryRefused(ExpiryRefused::CONFLICT, sprintf('The card %s owes %s, not the confirmed %s; nothing was released. Confirm the amount it owes now.',
                    CodeVault::mask((string) $code->code_last4), self::money($owed, (string) $card->currency), self::money($confirmedMinor, (string) $card->currency)));
            }

            $movement = $this->expire($card, $code, $actor);
            $reason = trim((string) $reason);
            $this->journal->record($codeId, 'expiry_released', $actor, ['amount_minor' => $owed, 'currency' => (string) $card->currency]
                + ($reason === '' ? [] : ['reason' => mb_substr(CodeMask::redact($reason), 0, 191)]));

            return $movement;
        });
    }

    /** @return array{0: object, 1: object} the card and its code, locked in the order every other writer uses */
    private function lock(int $codeId): array
    {
        return [
            DB::table('avoucher_gift_cards')->where('code_id', $codeId)->lockForUpdate()->first(),
            DB::table('avoucher_codes')->where('id', $codeId)->lockForUpdate()->first(),
        ];
    }

    private function expire(object $card, object $code, string $actor): ?object
    {
        // The last movement is part of the reference, so a retry finds it and a later credit expires anew.
        $last = (int) DB::table('avoucher_liability_movements')->where('code_id', $code->id)->max('id');

        return $this->liabilities->release((int) $code->id, Movement::EXPIRY, 'expiry:' . $code->uuid . ':' . $last, (int) $card->balance_minor,
            $actor, Carbon::parse($code->expires_at));
    }

    private function codeId(string $cardUuid): int
    {
        $id = DB::table('avoucher_codes as c')->join('avoucher_gift_cards as g', 'g.code_id', '=', 'c.id')
            ->where('c.type', CodeType::GIFT_CARD)->where('c.uuid', strtolower($cardUuid))->value('c.id');

        return $id !== null ? (int) $id : throw new ExpiryRefused(ExpiryRefused::NOT_FOUND, 'No gift card with that id.');
    }

    private static function expired(object $code, CarbonInterface $now): bool
    {
        return $code->status === CodeStatus::ACTIVE && $code->expires_at !== null && Carbon::parse($code->expires_at)->lessThanOrEqualTo($now);
    }

    /** The expiry day in the site's time zone, as a release confirms it. */
    public static function expiredOn(object $code): string
    {
        return Carbon::parse($code->expires_at)->toDateString();
    }

    private static function check(object $code, int $owed): void
    {
        $mask = CodeVault::mask((string) $code->code_last4);

        if (!self::expired($code, Carbon::now())) {
            throw new ExpiryRefused(ExpiryRefused::CONFLICT, $code->status === CodeStatus::ACTIVE
                ? "The card {$mask} has not expired; nothing is released." : "The card {$mask} is void; nothing is released.");
        }

        if ($owed <= 0) {
            throw new ExpiryRefused(ExpiryRefused::CONFLICT, "The card {$mask} owes nothing: it was spent or released already.");
        }
    }

    public static function money(int $minor, string $currency): string
    {
        return (new Money($minor, $currency))->toDecimalString() . ' ' . $currency;
    }
}
