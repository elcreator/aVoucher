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
        // aFina's ids of the payment, the refund fact and the refund; null when Finance did not record this credit now.
        public ?string $financePaymentId = null,
        public ?string $financeFactId = null,
        public ?string $financeRefundId = null,
    ) {
    }

    public function recorded(string $paymentId, string $factId, string $refundId): self
    {
        return new self($this->uuid, $this->redemptionUuid, $this->codeId, $this->amountMinor, $this->currency, $this->replayed, $paymentId, $factId, $refundId);
    }
}
