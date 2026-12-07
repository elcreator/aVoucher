<?php

/**
 * Registers and boots the aVoucher provider on a bare container without sCommerce, in a fresh
 * process, and prints the sCommerce and bridge classes it declared (expected: none).
 */

require dirname(__DIR__) . '/bootstrap.php';

use Elcreator\aVoucher\aVoucherServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));

$provider = new aVoucherServiceProvider($app);
$provider->register();
$provider->boot();

echo json_encode([
    'declared' => array_values(array_filter(get_declared_classes(), static fn (string $class) => str_starts_with($class, 'Seiger\\')
        || str_starts_with($class, 'Elcreator\\aVoucher\\SCommerce\\'))),
    'supported' => aVoucherServiceProvider::scommerceSupported(),
    'promo' => aVoucherServiceProvider::promoSupported(),
    'snippets' => array_keys(AvoucherTestCore::$snippets),
]);
