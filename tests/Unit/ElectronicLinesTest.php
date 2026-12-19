<?php

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aVoucher\aVoucherServiceProvider;

/** Boots the provider's declaration step only, on the test container. */
function avoucherDeclare($app): void
{
    $provider = new aVoucherServiceProvider($app);
    $method = new ReflectionMethod($provider, 'declareElectronicLines');
    $method->invoke($provider);
}

it('declares an e-mailed gift card line as electronic with the gift card reason', function () {
    $app = avoucherBoot();
    $app->singleton(ElectronicReasons::class);
    avoucherDeclare($app);
    $reasons = $app->make(ElectronicReasons::class);

    expect($reasons->of(avoucherLine('GIFT-25')))->toBe(ElectronicReason::GIFT_CARD)
        ->and($reasons->of(avoucherLine('gift-50')))->toBe(ElectronicReason::GIFT_CARD)
        ->and($reasons->of(avoucherLine('MUG-1')))->toBeNull();
})->skip(!class_exists(ElectronicReasons::class), 'needs an aFina with ElectronicReasons');

it('does not declare a card line that is shipped, not e-mailed or switched off', function (array $config, bool $shipped) {
    $app = avoucherBoot($config);
    $app->singleton(ElectronicReasons::class);
    avoucherDeclare($app);

    expect($app->make(ElectronicReasons::class)->of(avoucherLine('GIFT-25', '1', 2500, 'EUR', $shipped)))->toBeNull();
})->with([
    'physical goods' => [[], true],
    'physical goods, require_virtual off' => [['gift_cards.require_virtual' => false], true],
    'delivery.mail off' => [['delivery.mail' => false], false],
    'gift cards off' => [['gift_cards.enabled' => false], false],
])->skip(!class_exists(ElectronicReasons::class), 'needs an aFina with ElectronicReasons');

it('boots without the registry of an older aFina', function () {
    $app = avoucherBoot();
    $provider = new aVoucherServiceProvider($app);
    $method = new ReflectionMethod($provider, 'declareElectronicLines');

    // With no registry bound it must not touch the container: nothing is resolved or thrown.
    $method->invoke($provider);

    expect(class_exists(ElectronicReasons::class) || !$app->bound('Elcreator\aFina\Commerce\ElectronicReasons'))->toBeTrue();
});

it('does not declare a card line the issuer would refuse', function (string $sku, string $quantity, int $price, int $productId) {
    $app = avoucherBoot();
    $app->singleton(ElectronicReasons::class);
    avoucherDeclare($app);
    $line = avoucherLine($sku, $quantity, $price, 'EUR', false, $productId);

    expect($app->make(ElectronicReasons::class)->of($line))->toBeNull();
})->with([
    'no catalogue product' => ['GIFT-25', '1', 2500, 0],
    'zero price' => ['GIFT-25', '1', 0, 5],
    'fractional quantity' => ['GIFT-25', '1.5', 2500, 5],
    'zero quantity' => ['GIFT-25', '0', 2500, 5],
    'quantity above the limit' => ['GIFT-25', '51', 2500, 5],
])->skip(!class_exists(ElectronicReasons::class), 'needs an aFina with ElectronicReasons');

it('declares a card line the issuer accepts, even with a decimal whole quantity', function () {
    $app = avoucherBoot();
    $app->singleton(ElectronicReasons::class);
    avoucherDeclare($app);

    expect($app->make(ElectronicReasons::class)->of(avoucherLine('GIFT-25', '3.0')))->toBe(ElectronicReason::GIFT_CARD);
})->skip(!class_exists(ElectronicReasons::class), 'needs an aFina with ElectronicReasons');
