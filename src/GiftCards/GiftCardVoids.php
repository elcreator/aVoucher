<?php

namespace Elcreator\aVoucher\GiftCards;

use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeStatus;
use Illuminate\Support\Facades\DB;

/**
 * Extension point for refunds: voids the unused cards of a refunded order. aFina Finance has no
 * refund event yet, so nothing calls this automatically; a refund subscriber will.
 * A card already (partly) spent is kept for the operator to settle.
 */
final class GiftCardVoids
{
    public function __construct(private GiftCardRepository $cards, private CodeRepository $codes, private LiabilityLedger $liabilities)
    {
    }

    /** @return array{voided: int, kept: int} */
    public function voidUnused(string $source, string $localId, string $environment, string $actor, string $reason): array
    {
        $voided = $kept = 0;

        foreach ($this->cards->forOrder($source, $localId, $environment) as $row) {
            if ($row->status !== CodeStatus::ACTIVE) {
                continue;
            }

            if ((int) $row->balance_minor !== (int) $row->amount_minor) {
                $kept++;
                continue;
            }

            $voided += DB::transaction(function () use ($row, $actor, $reason): bool {
                $card = DB::table('avoucher_gift_cards')->where('code_id', $row->id)->lockForUpdate()->first();

                if ((int) $card->balance_minor !== (int) $card->amount_minor || !$this->codes->void((int) $row->id, $actor, $reason)) {
                    return false;
                }

                // The sale is undone: what the card owed goes back to the buyer with the refund.
                $this->liabilities->release((int) $row->id, Movement::REFUND, 'refund:' . $row->uuid, (int) $card->balance_minor, $actor);

                return true;
            }) ? 1 : 0;
        }

        return ['voided' => $voided, 'kept' => $kept];
    }
}
