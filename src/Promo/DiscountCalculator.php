<?php

namespace Elcreator\aVoucher\Promo;

/**
 * Computes a promo discount: a reduction of the price before tax, never a payment.
 *
 * - Gift card lines are never discounted (they are prepaid money), shipping only with
 *   `include_shipping`, deposits never (they are not part of a line total here).
 * - The discount never exceeds what is eligible, so nothing goes below zero; with stacking,
 *   each promotion works on what earlier ones left.
 * - It is spread over the eligible lines in proportion to their amounts (largest remainder), so
 *   the parts add up to the total exactly and each line's tax base shrinks by its own part.
 */
final class DiscountCalculator
{
    public const CURRENCY = 'PROMO_CURRENCY';
    public const MIN_SUBTOTAL = 'PROMO_MIN_SUBTOTAL';
    public const NOT_APPLICABLE = 'PROMO_NOT_APPLICABLE';

    private const SHIPPING = "\0shipping";

    /**
     * @param array<string, int> $taken discounts per line key of promotions applied before
     * @param int $takenShipping shipping discount of promotions applied before
     */
    public function compute(PromoRule $rule, Basket $basket, array $taken = [], int $takenShipping = 0): Discount
    {
        if ($rule->currencyBound() && strtoupper($basket->currency) !== $rule->currency) {
            return Discount::refused(self::CURRENCY);
        }

        if ($rule->minSubtotalMinor !== null && $basket->subtotalMinor() < $rule->minSubtotalMinor) {
            return Discount::refused(self::MIN_SUBTOTAL);
        }

        $parts = [];

        foreach ($basket->lines as $line) {
            $left = $line->totalMinor - ($taken[$line->key] ?? 0);

            if (!$line->giftCard && $left > 0 && self::inScope($rule, $line)) {
                $parts[$line->key] = ($parts[$line->key] ?? 0) + $left;
            }
        }

        if ($parts === []) {
            return Discount::refused(self::NOT_APPLICABLE);
        }

        if ($rule->includeShipping && $basket->shippingMinor - $takenShipping > 0) {
            $parts[self::SHIPPING] = $basket->shippingMinor - $takenShipping;
        }

        $base = array_sum($parts);
        $total = $rule->type === PromoRule::PERCENT
            ? intdiv($base * (int) $rule->percentBp + 5000, 10000) // half up
            : min((int) $rule->amountMinor, $base);

        if ($total <= 0) {
            return Discount::refused(self::NOT_APPLICABLE);
        }

        $spread = self::spread($total, $parts);
        $shipping = $spread[self::SHIPPING] ?? 0;
        unset($spread[self::SHIPPING]);

        return Discount::of($spread, $shipping);
    }

    /**
     * The tax part of a discount on a line with a known rate: `net` lowers the tax base, `tax`
     * the tax. Null without a rate.
     *
     * @return array{net: int, tax: int}|null
     */
    public static function split(int $discountMinor, ?float $rate, bool $pricesIncludeTax = true): ?array
    {
        if ($rate === null || $rate < 0) {
            return null;
        }

        if ($pricesIncludeTax) {
            $tax = (int) round($discountMinor * $rate / (100 + $rate));

            return ['net' => $discountMinor - $tax, 'tax' => $tax];
        }

        return ['net' => $discountMinor, 'tax' => (int) round($discountMinor * $rate / 100)];
    }

    public static function inScope(PromoRule $rule, BasketLine $line): bool
    {
        if ($rule->skus === [] && $rule->categoryIds === []) {
            return true;
        }

        return array_intersect($line->skus, $rule->skus) !== [] || array_intersect($line->categoryIds, $rule->categoryIds) !== [];
    }

    /**
     * Largest remainder: floor shares first, then one unit each to the largest fractions (ties:
     * first listed). No part exceeds its weight because the total never exceeds the sum.
     *
     * @param array<string, int> $weights
     * @return array<string, int>
     */
    private static function spread(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $shares = [];
        $order = [];
        $index = 0;

        foreach ($weights as $key => $weight) {
            $shares[$key] = intdiv($total * $weight, $sum);
            $order[] = [$key, ($total * $weight) % $sum, $index++];
        }

        usort($order, static fn (array $a, array $b) => $b[1] <=> $a[1] ?: $a[2] <=> $b[2]);
        $left = $total - array_sum($shares);

        foreach ($order as [$key]) {
            if ($left <= 0) {
                break;
            }

            if ($shares[$key] < $weights[$key]) {
                $shares[$key]++;
                $left--;
            }
        }

        return $shares;
    }
}
