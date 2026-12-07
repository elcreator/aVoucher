<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoUsage;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Wires promo codes into sCommerce's order hooks. Referenced only after the service provider's
 * own capability check (PHP 8.4, the order model and sCommerce's order events), separately from
 * the gift card payment bridge: promo codes need no payment classes.
 */
final class PromoBridge
{
    public const BEFORE_CREATE = 'sCommerce.BeforeOrderCreate';
    public const CREATED = 'sCommerce.OrderCreated';
    public const PAYMENT_STATUS = 'sCommerce.OrderPaymentStatusChanged';
    public const CANCELLED = 'sCommerce.OrderCancelled';
    public const DELETED = 'sCommerce.OrderDeleted';

    /** Idempotent per container. */
    public static function register(Container $app, string $orderModel = GiftCardBridge::ORDER_MODEL): void
    {
        if ($app->bound(PromoCheckout::class)) {
            return;
        }

        $app->singleton(PromoCheckout::class, static fn ($app) => new PromoCheckout($orderModel, $app->make(PromoRedeemer::class), $app->make(PromoUsage::class), self::logger($app)));
        $app->instance(PromoRedeemer::CART, static fn () => $app->make(PromoCheckout::class)->basketFromCart());
        $app->instance(PromoUsage::RECONCILE, static fn (): array => $app->make(PromoCheckout::class)->reconcile());

        if (!$app->bound('events')) {
            return;
        }

        $events = $app->make('events');
        // Not caught: a code that no longer applies must stop the order.
        $events->listen(self::BEFORE_CREATE, static function (array $payload = []) use ($app): void {
            $app->make(PromoCheckout::class)->beforeCreate($payload);
        });

        foreach ([self::CREATED => false, self::PAYMENT_STATUS => false, self::CANCELLED => true, self::DELETED => true] as $event => $cancelled) {
            $events->listen($event, static function (array $payload = []) use ($app, $cancelled): void {
                $app->make(PromoCheckout::class)->onOrderEvent($payload, $cancelled);
            });
        }
    }

    private static function logger(Container $app): LoggerInterface
    {
        try {
            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
        } catch (\Throwable) {
            $logger = null;
        }

        return $logger instanceof LoggerInterface ? $logger : new NullLogger();
    }
}
