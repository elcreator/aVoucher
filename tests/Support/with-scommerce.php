<?php

/**
 * Boots the aVoucher provider in a fresh process with the sCommerce stubs and a stand-in order
 * model, and prints whether the capability guard wired the gift card bridge (PHP 8.4 only).
 */

namespace {
    require dirname(__DIR__) . '/bootstrap.php';
    require __DIR__ . '/FakeModels.php';
    require __DIR__ . '/SCommerceStubs.php';
}

namespace Seiger\sCommerce\Models {
    class sOrder extends \AvoucherTests\Fake\FakeOrder
    {
    }
}

namespace {
    use Elcreator\aVoucher\aVoucherServiceProvider;
    use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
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
        'supported' => aVoucherServiceProvider::scommerceSupported(),
        'wired' => $app->bound(GiftCardCheckout::class),
        'listens' => $app->make('events')->hasListeners('sCommerce.OrderCancelled'),
    ]);
}
