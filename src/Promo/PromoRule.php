<?php

namespace Elcreator\aVoucher\Promo;

use Elcreator\aFina\Events\Money;

/**
 * The discount rule of a promotion. Amounts are minor units in `currency`; a percent is in basis
 * points (1000 = 10 %). An empty SKU and category scope means every product line.
 */
final readonly class PromoRule
{
    public const PERCENT = 'percent';
    public const FIXED = 'fixed';

    /**
     * @param list<string> $skus uppercase
     * @param list<int> $categoryIds
     */
    public function __construct(
        public string $type,
        public ?int $percentBp = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public ?int $minSubtotalMinor = null,
        public array $skus = [],
        public array $categoryIds = [],
        public bool $includeShipping = false,
        public bool $stackable = false,
    ) {
        if ($type === self::PERCENT && ($percentBp === null || $percentBp < 1 || $percentBp > 10000)) {
            throw new \InvalidArgumentException('A percent discount is more than 0 and at most 100 %.');
        }

        if ($type === self::FIXED && ($amountMinor === null || $amountMinor < 1 || $currency === null)) {
            throw new \InvalidArgumentException('A fixed discount needs a positive amount and its currency.');
        }

        if (!in_array($type, [self::PERCENT, self::FIXED], true)) {
            throw new \InvalidArgumentException('A discount is percent or fixed.');
        }

        if ($minSubtotalMinor !== null && ($minSubtotalMinor < 0 || $currency === null)) {
            throw new \InvalidArgumentException('A minimum subtotal needs its currency.');
        }
    }

    /** @param object $row an `avoucher_promotions` row */
    public static function fromRow(object $row): self
    {
        $list = static fn ($json): array => is_string($json) && $json !== '' ? (array) json_decode($json, true) : [];

        return new self(
            (string) $row->discount_type,
            $row->percent_bp === null ? null : (int) $row->percent_bp,
            $row->amount_minor === null ? null : (int) $row->amount_minor,
            $row->currency === null ? null : (string) $row->currency,
            $row->min_subtotal_minor === null ? null : (int) $row->min_subtotal_minor,
            array_values(array_map('strval', $list($row->skus))),
            array_values(array_map('intval', $list($row->category_ids))),
            (bool) $row->include_shipping,
            (bool) $row->stackable,
        );
    }

    /** `10 %` or `5.00 EUR`, for customers and managers. */
    public function offer(): string
    {
        return $this->type === self::PERCENT
            ? rtrim(rtrim(number_format((int) $this->percentBp / 100, 2, '.', ''), '0'), '.') . ' %'
            : (new Money((int) $this->amountMinor, (string) $this->currency))->toDecimalString() . ' ' . $this->currency;
    }

    /** Whether the rule names amounts, so it only applies to orders in its currency. */
    public function currencyBound(): bool
    {
        return $this->type === self::FIXED || $this->minSubtotalMinor !== null;
    }
}
