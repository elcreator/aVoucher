<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Seiger\sCommerce\Events\EventScope;
use Seiger\sCommerce\Models\sPaymentMethod;

/**
 * Wires gift card payments into sCommerce. Referenced only after the capability check in the
 * service provider (PHP 8.4 and the sCommerce order, payment method and ledger classes), so a
 * site without sCommerce never loads a class of this namespace.
 */
final class GiftCardBridge
{
    public const ORDER_MODEL = 'Seiger\sCommerce\Models\sOrder';
    public const FACADE = 'Seiger\sCommerce\sCommerce';
    public const CHECKOUT = 'Seiger\sCommerce\Checkout\sCheckout';
    public const CANCELLED = 'sCommerce.OrderCancelled';

    /**
     * Idempotent per container. Needs aFina Finance (InternalPayments bound): without it a card
     * payment could not become a Finance fact, so the method is not wired at all.
     */
    public static function register(Container $app, string $orderModel = self::ORDER_MODEL): void
    {
        if ($app->bound(GiftCardCheckout::class)) {
            return;
        }

        if (!$app->bound(InternalPayments::class)) {
            self::logger($app)->warning('aVoucher did not wire the gift card payment: aFina Finance (InternalPayments) is not registered.');

            return;
        }

        $app->singleton(PayableOrders::class, static fn ($app) => new PayableOrders(
            $orderModel,
            $app->make(PaymentQueries::class),
            static fn (): int => (int) evo()->getLoginUserID('web'),
            self::lockedRead($app),
        ));
        $app->singleton(GiftCardCheckout::class, static fn ($app) => new GiftCardCheckout(
            $orderModel,
            $app->make(GiftCardRedeemer::class),
            $app->make(GiftCardBalance::class),
            $app->make(RedeemSettings::class),
            self::logger($app),
            $app->make(InternalPayments::class),
            $app->make(PayableOrders::class),
        ));
        $app->singleton(OrderPay::class, static fn ($app) => new OrderPay(
            $app->make(PayableOrders::class),
            $app->make(GiftCardCheckout::class),
            self::logger($app),
            static fn (string $method, array $data): array => $app->make(self::CHECKOUT)->payOrder($method, $data),
            static fn (\Closure $work): array => class_exists(EventScope::class)
                ? EventScope::run('storefront_pay', (int) evo()->getLoginUserID('web'), $work) : $work(),
        ));
        $app->singleton(OrderRefunds::class, static fn ($app) => new OrderRefunds($orderModel, $app->make(GiftCardRefunds::class), $app->make(RedeemSettings::class), self::logger($app)));
        $app->singleton(PaymentMethodInstaller::class);

        // The code field refuses a card in another currency than the cart.
        $facade = self::FACADE;
        $app->instance(GiftCardRedeemer::CART_CURRENCY, static fn (): ?string => class_exists($facade) && method_exists($facade, 'currentCurrency') ? (string) $facade::currentCurrency() : null);

        // sCommerce lists methods from the active rows only: keep the row in step with `redeem.enabled`.
        try {
            $app->make(PaymentMethodInstaller::class)->sync($app->make(RedeemSettings::class)->enabled);
        } catch (\Throwable) {
            // no table yet (before the migrations): nothing to sync
        }

        // An inactive `giftcard` row of `s_payment_methods` switches code entry and holds off like the setting; no row: not switched off.
        $app->instance(GiftCardRedeemer::METHOD_ACTIVE, static function (): bool {
            try {
                $row = sPaymentMethod::query()->where('name', GiftCardCheckout::NAME)->where('identifier', '')->first();

                return $row === null || (bool) $row->active;
            } catch (\Throwable) {
                return false;
            }
        });

        if ($app->bound('events')) {
            $app->make('events')->listen(self::CANCELLED, static function (array $payload = []) use ($app): void {
                $app->make(OrderRefunds::class)->onCancelled($payload);
            });
        }

        if (class_exists(Artisan::class)) {
            Artisan::starting(static fn (Artisan $artisan) => $artisan->resolveCommands([InstallPaymentMethodCommand::class]));
        }
    }

    /**
     * aFina's locked read of the money on its way, while its sCommerce bridge tells which captures the ledger shows. Without
     * that (aFina's `scommerce.enabled` off) every order with a capture, even a card's own, would be unknown: the older check.
     */
    private static function lockedRead(Container $app): bool
    {
        return method_exists(PaymentQueries::class, 'onItsWay') && $app->bound(OrderSources::class)
            && $app->make(OrderSources::class)->captureRecords(GiftCardCheckout::ORDER_SOURCE) !== null;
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
