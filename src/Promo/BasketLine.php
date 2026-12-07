<?php

namespace Elcreator\aVoucher\Promo;

/** One order or cart line as the discount sees it: the line total in minor units, no deposit. */
final readonly class BasketLine
{
    /**
     * @param list<string> $skus the variant and product SKU, uppercase
     * @param list<int> $categoryIds
     * @param float|null $taxRate percent, when a tax listener supplied it
     */
    public function __construct(
        public string $key,
        public array $skus,
        public int $totalMinor,
        public bool $giftCard = false,
        public array $categoryIds = [],
        public ?float $taxRate = null,
        public bool $pricesIncludeTax = true,
    ) {
    }
}
