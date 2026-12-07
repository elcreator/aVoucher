<?php

namespace Elcreator\aVoucher\Promo;

/** A promo code held by the session: its use, promotion and code rows, and how it is shown. */
final readonly class AppliedPromo
{
    public function __construct(public object $use, public object $promotion, public object $code, public string $label)
    {
    }

    public function rule(): PromoRule
    {
        return PromoRule::fromRow($this->promotion);
    }
}
