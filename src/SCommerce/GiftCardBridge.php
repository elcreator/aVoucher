<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Models\sPaymentMethod;
use Psr\Log\NullLogger;

/**
 * Wires gift card payments into sCommerce. Referenced only after the capability check in the
 * service provider (PHP 8.4 and the sCommerce order, payment method and ledger classes), so a
 * site without sCommerce never loads a class of this namespace.
 */
final class GiftCardBridge
{
    public const ORDER_MODEL = 'Seiger\sCommerce\Models\sOrder';
    public const FACADE = 'Seiger\sCommerce\sCommerce';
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

        $app->singleton(GiftCardCheckout::class, static fn ($app) => new GiftCardCheckout(
            $orderModel,
            $app->make(GiftCardRedeemer::class),
            $app->make(GiftCardBalance::class),
            $app->make(RedeemSettings::class),
            self::logger($app),
            $app->make(InternalPayments::class),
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
