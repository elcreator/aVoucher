<?php

namespace Elcreator\aVoucher\Promo;

/** What a discount is computed on: product lines and shipping, in the order currency. */
final readonly class Basket
{
    /** @param list<BasketLine> $lines */
    public function __construct(
        public string $currency,
        public array $lines,
        public int $shippingMinor = 0,
        public ?float $shippingTaxRate = null,
    ) {
    }

    /** Goods subtotal for the minimum order value: product lines without gift cards (prepaid money, not a purchase). */
    public function subtotalMinor(): int
    {
        return array_sum(array_map(static fn (BasketLine $line) => $line->giftCard ? 0 : $line->totalMinor, $this->lines));
    }
}
