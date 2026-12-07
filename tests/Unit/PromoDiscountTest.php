<?php

use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\BasketLine;
use Elcreator\aVoucher\Promo\DiscountCalculator;
use Elcreator\aVoucher\Promo\PromoRule;

function avoucherBasket(array $lines, int $shipping = 0, string $currency = 'EUR'): Basket
{
    return new Basket($currency, $lines, $shipping);
}

function avoucherBasketLine(string $key, int $minor, string $sku = 'SHIRT', array $categories = [], bool $giftCard = false, ?float $taxRate = null): BasketLine
{
    return new BasketLine($key, [$sku], $minor, $giftCard, $categories, $taxRate);
}

it('takes a percent off the eligible lines, spread so the parts add up exactly', function () {
    $basket = avoucherBasket([avoucherBasketLine('1:0', 1999), avoucherBasketLine('2:0', 1001), avoucherBasketLine('3:0', 3)]);

    $discount = (new DiscountCalculator())->compute(new PromoRule(PromoRule::PERCENT, 1000), $basket);

    // 10 % of 30.03 is 3.003, half up to 3.00; the split follows the line amounts.
    expect($discount->ok())->toBeTrue()
        ->and($discount->totalMinor())->toBe(300)
        ->and($discount->lines)->toBe(['1:0' => 200, '2:0' => 100])
        ->and($discount->shippingMinor)->toBe(0);
});

it('takes a fixed amount off, never more than the eligible lines', function () {
    $calc = new DiscountCalculator();
    $basket = avoucherBasket([avoucherBasketLine('1:0', 1000), avoucherBasketLine('2:0', 2000)]);

    $five = $calc->compute(new PromoRule(PromoRule::FIXED, null, 500, 'EUR'), $basket);
    $huge = $calc->compute(new PromoRule(PromoRule::FIXED, null, 10000, 'EUR'), $basket);

    expect($five->lines)->toBe(['1:0' => 167, '2:0' => 333])
        ->and($five->totalMinor())->toBe(500)
        // Never below zero: at most the 30.00 the lines cost.
        ->and($huge->totalMinor())->toBe(3000)
        ->and($huge->lines)->toBe(['1:0' => 1000, '2:0' => 2000]);
});

it('refuses a fixed amount in another currency and applies a percent in any', function () {
    $calc = new DiscountCalculator();
    $basket = avoucherBasket([avoucherBasketLine('1:0', 1000)], 0, 'USD');

    expect($calc->compute(new PromoRule(PromoRule::FIXED, null, 500, 'EUR'), $basket)->refusal)->toBe(DiscountCalculator::CURRENCY)
        ->and($calc->compute(new PromoRule(PromoRule::PERCENT, 1000), $basket)->totalMinor())->toBe(100)
        ->and($calc->compute(new PromoRule(PromoRule::PERCENT, 1000, null, 'EUR', 500), $basket)->refusal)->toBe(DiscountCalculator::CURRENCY);
});

it('needs the minimum goods subtotal, without gift cards', function () {
    $calc = new DiscountCalculator();
    $rule = new PromoRule(PromoRule::PERCENT, 1000, null, 'EUR', 5000);
    $short = avoucherBasket([avoucherBasketLine('1:0', 3000), avoucherBasketLine('9:0', 2500, 'GIFT-25', [], true)], 1000);
    $enough = avoucherBasket([avoucherBasketLine('1:0', 3000), avoucherBasketLine('2:0', 2000)]);

    expect($calc->compute($rule, $short)->refusal)->toBe(DiscountCalculator::MIN_SUBTOTAL)
        ->and($calc->compute($rule, $enough)->totalMinor())->toBe(500);
});

it('limits the discount to the scoped SKUs and categories', function () {
    $calc = new DiscountCalculator();
    $basket = avoucherBasket([
        avoucherBasketLine('1:0', 1000, 'SHIRT', [5]),
        avoucherBasketLine('2:0', 2000, 'SHOES', [7, 3]),
        avoucherBasketLine('3:0', 4000, 'HAT', [9]),
    ]);

    $bySku = $calc->compute(new PromoRule(PromoRule::PERCENT, 5000, skus: ['SHOES']), $basket);
    $byCategory = $calc->compute(new PromoRule(PromoRule::PERCENT, 5000, categoryIds: [3, 5]), $basket);
    $none = $calc->compute(new PromoRule(PromoRule::PERCENT, 5000, skus: ['SOCKS']), $basket);

    expect($bySku->lines)->toBe(['2:0' => 1000])
        ->and($byCategory->lines)->toBe(['1:0' => 500, '2:0' => 1000])
        ->and($none->refusal)->toBe(DiscountCalculator::NOT_APPLICABLE);
});

it('never discounts gift card lines, and shipping only when configured', function () {
    $calc = new DiscountCalculator();
    $basket = avoucherBasket([avoucherBasketLine('1:0', 2000), avoucherBasketLine('9:0', 5000, 'GIFT-50', [], true)], 500);

    $plain = $calc->compute(new PromoRule(PromoRule::PERCENT, 10000), $basket);
    $shipping = $calc->compute(new PromoRule(PromoRule::PERCENT, 10000, includeShipping: true), $basket);
    $onlyCards = $calc->compute(new PromoRule(PromoRule::PERCENT, 1000), avoucherBasket([avoucherBasketLine('9:0', 5000, 'GIFT-50', [], true)], 500));

    expect($plain->lines)->toBe(['1:0' => 2000])
        ->and($plain->shippingMinor)->toBe(0)
        ->and($shipping->lines)->toBe(['1:0' => 2000])
        ->and($shipping->shippingMinor)->toBe(500)
        ->and($onlyCards->refusal)->toBe(DiscountCalculator::NOT_APPLICABLE);
});

it('lets a stacked code work only on what the earlier one left', function () {
    $calc = new DiscountCalculator();
    $basket = avoucherBasket([avoucherBasketLine('1:0', 1000)]);

    $first = $calc->compute(new PromoRule(PromoRule::FIXED, null, 800, 'EUR'), $basket);
    $second = $calc->compute(new PromoRule(PromoRule::FIXED, null, 800, 'EUR'), $basket, $first->lines);

    expect($first->totalMinor())->toBe(800)
        ->and($second->totalMinor())->toBe(200)
        ->and($calc->compute(new PromoRule(PromoRule::FIXED, null, 1, 'EUR'), $basket, ['1:0' => 1000])->refusal)->toBe(DiscountCalculator::NOT_APPLICABLE);
});

it('lowers the tax base by the net part of the discount', function () {
    $discount = (new DiscountCalculator())->compute(new PromoRule(PromoRule::PERCENT, 1000), avoucherBasket([avoucherBasketLine('1:0', 12300, taxRate: 23.0)]));
    $split = DiscountCalculator::split($discount->lines['1:0'], 23.0);

    // A 123.00 line with 23 % VAT has a base of 100.00; 10 % off leaves a base of 90.00 and 20.70 VAT.
    expect($discount->totalMinor())->toBe(1230)
        ->and($split)->toBe(['net' => 1000, 'tax' => 230])
        ->and(10000 - $split['net'])->toBe(9000)
        ->and(DiscountCalculator::split(1000, 20.0, false))->toBe(['net' => 1000, 'tax' => 200])
        ->and(DiscountCalculator::split(1000, null))->toBeNull();
});

it('validates the rule itself', function (array $args) {
    expect(fn () => new PromoRule(...$args))->toThrow(InvalidArgumentException::class);
})->with([
    'no percent' => [[PromoRule::PERCENT]],
    'over 100 %' => [[PromoRule::PERCENT, 10001]],
    'fixed without currency' => [[PromoRule::FIXED, null, 500]],
    'zero amount' => [[PromoRule::FIXED, null, 0, 'EUR']],
    'minimum without currency' => [[PromoRule::PERCENT, 1000, null, null, 500]],
    'other type' => [['bogo', 1000]],
]);
