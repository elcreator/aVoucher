<?php

namespace Elcreator\aVoucher\Accounting;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\Journal;
use Illuminate\Support\Facades\DB;

/**
 * Records an `expiry` movement for every active card past its expiry date that still owes money,
 * dated at the expiry. The card keeps its balance: whether the holder may still spend it, and
 * how the expired amount is booked, follows local rules and the accountant (see docs/accounting.md).
 * Money credited onto an expired card later is expired again by the next run.
 */
final class Expiries
{
    public function __construct(private LiabilityLedger $liabilities)
    {
    }

    /** @return int movements recorded */
    public function sweep(int $limit = 200, ?CarbonInterface $now = null): int
    {
        $now ??= Carbon::now();
        // Built with the query builder, so table prefixes apply: owed is the last movement's liability, else the balance.
        $last = DB::table('avoucher_liability_movements as m')->select('m.liability_minor')->whereColumn('m.code_id', 'c.id')->orderByDesc('m.id')->limit(1);
        $moved = DB::table('avoucher_liability_movements as n')->whereColumn('n.code_id', 'c.id');
        $ids = DB::table('avoucher_codes as c')->join('avoucher_gift_cards as g', 'g.code_id', '=', 'c.id')
            ->where('c.type', CodeType::GIFT_CARD)->where('c.status', CodeStatus::ACTIVE)
            ->whereNotNull('c.expires_at')->where('c.expires_at', '<=', $now)
            ->where(static fn ($q) => $q->where(static fn ($q) => $q->whereNotExists($moved)->where('g.balance_minor', '>', 0))
                ->orWhere($last, '>', 0))
            ->orderBy('c.id')->limit($limit)->pluck('c.id')->all();
        $recorded = 0;

        foreach ($ids as $id) {
            $recorded += DB::transaction(function () use ($id, $now): int {
                $card = DB::table('avoucher_gift_cards')->where('code_id', $id)->lockForUpdate()->first();
                $code = DB::table('avoucher_codes')->where('id', $id)->lockForUpdate()->first();

                // Voided or extended since it was selected: nothing expires.
                if ($code->status !== CodeStatus::ACTIVE || $code->expires_at === null || Carbon::parse($code->expires_at)->greaterThan($now)) {
                    return 0;
                }

                // The last movement is part of the reference, so a retry finds it and a later credit expires anew.
                $last = (int) DB::table('avoucher_liability_movements')->where('code_id', $id)->max('id');

                return $this->liabilities->release((int) $id, Movement::EXPIRY, 'expiry:' . $code->uuid . ':' . $last, (int) $card->balance_minor,
                    Journal::SYSTEM, Carbon::parse($code->expires_at)) === null ? 0 : 1;
            });
        }

        return $recorded;
    }
}
