<?php

namespace Elcreator\aVoucher\Redemption;

/** A captured hold: the card paid `amountMinor` of an order; `uuid` is the shop's payment reference. */
final readonly class Capture
{
    public function __construct(
        public string $uuid,
        public int $codeId,
        public string $last4,
        public int $amountMinor,
        public string $currency,
        public string $environment,
        public string $issuer,
        public int $balanceMinor,
        public string $kind,
        // The card's treatment and its liability movement, for the Finance capture and the shop's ledger row.
        public ?string $treatment = null,
        public ?string $movementUuid = null,
    ) {
    }
}
