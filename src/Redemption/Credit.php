<?php

namespace Elcreator\aVoucher\Redemption;

/** Money paid back onto a card; `uuid` is the shop's refund reference. */
final readonly class Credit
{
    public function __construct(
        public string $uuid,
        public string $redemptionUuid,
        public int $codeId,
        public int $amountMinor,
        public string $currency,
        /** True when the reference was credited before and nothing changed now. */
        public bool $replayed = false,
    ) {
    }
}
