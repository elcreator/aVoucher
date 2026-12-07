<?php

namespace Elcreator\aVoucher\GiftCards;

use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeStatus;

/**
 * Extension point for refunds: voids the unused cards of a refunded order. aFina Finance has no
 * refund event yet, so nothing calls this automatically; a refund subscriber will.
 * A card already (partly) spent is kept for the operator to settle.
 */
final class GiftCardVoids
{
    public function __construct(private GiftCardRepository $cards, private CodeRepository $codes)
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

            $voided += $this->codes->void((int) $row->id, $actor, $reason) ? 1 : 0;
        }

        return ['voided' => $voided, 'kept' => $kept];
    }
}
