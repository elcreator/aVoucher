<?php

namespace Elcreator\aVoucher\Promo;

/** The answer to a promo code entry: the applied code (with a preview on the current cart when known), or one refusal code. */
final readonly class PromoApplyResult
{
    private function __construct(public ?AppliedPromo $promo, public ?Discount $preview, public ?string $error)
    {
    }

    public static function applied(AppliedPromo $promo, ?Discount $preview = null): self
    {
        return new self($promo, $preview, null);
    }

    public static function refused(string $error): self
    {
        return new self(null, null, $error);
    }

    public function ok(): bool
    {
        return $this->promo !== null;
    }

    /** Translation key of the customer message. */
    public function messageKey(): string
    {
        return $this->promo !== null ? 'aVoucher::global.promo_applied' : PromoRefused::messageKey((string) $this->error);
    }
}
