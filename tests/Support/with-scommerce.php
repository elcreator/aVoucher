<?php

/**
 * Boots the aVoucher provider in a fresh process with the sCommerce stubs and a stand-in order
 * model, and prints whether the capability guards wired the gift card and promo bridges (PHP 8.4 only).
 * Finance is bound as FinanceServiceProvider binds it, unless the argument `no-finance` is given.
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

namespace Seiger\sCommerce {
    /** Feature detection as sCommerce documents it. */
    class sCommerce
    {
        public const INTEGRATION_EVENTS_VERSION = 1;

        public static function supportsIntegration(string $feature): bool
        {
            return $feature === 'order-events';
        }
    }
}

namespace {
    use Elcreator\aFina\Events\EventPublisher;
    use Elcreator\aFina\Events\SubscriptionRegistry;
    use Elcreator\aFina\Finance\Internal\InternalPayments;
    use Elcreator\aFina\Finance\ProviderRegistry;
    use Elcreator\aFina\Outbox\OutboxPublisher;
    use Elcreator\aVoucher\aVoucherServiceProvider;
    use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
    use Elcreator\aVoucher\SCommerce\PromoCheckout;
    use Illuminate\Config\Repository;
    use Illuminate\Container\Container;
    use Illuminate\Events\Dispatcher;

    $app = new Container();
    Container::setInstance($app);
    $app->instance('config', new Repository());
    $app->instance('events', new Dispatcher($app));
    $finance = ($argv[1] ?? '') !== 'no-finance';

    if ($finance) {
        $app->singleton(ProviderRegistry::class);
        $app->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher(new SubscriptionRegistry(), 'local'));
        $app->singleton(InternalPayments::class);
    }

    $provider = new aVoucherServiceProvider($app);
    $provider->register();
    $provider->boot();

    echo json_encode([
        'supported' => aVoucherServiceProvider::scommerceSupported(),
        'wired' => $app->bound(GiftCardCheckout::class),
        'listens' => $app->make('events')->hasListeners('sCommerce.OrderCancelled'),
        'promo' => aVoucherServiceProvider::promoSupported() && $app->bound(PromoCheckout::class),
        'promoListens' => $app->make('events')->hasListeners('sCommerce.BeforeOrderCreate') && $app->make('events')->hasListeners('sCommerce.OrderPaymentStatusChanged'),
        'sources' => $finance ? $app->make(ProviderRegistry::class)->internalSources() : [],
    ]);
}
