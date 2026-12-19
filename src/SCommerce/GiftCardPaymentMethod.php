<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Illuminate\Container\Container;
use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
use Seiger\sCommerce\Payment\BasePaymentMethod;

/**
 * The sCommerce payment method "Gift card" (`s_payment_methods` row `giftcard`, added by
 * `php artisan avoucher:giftcards:payment-method`). It pays from the cards the customer entered
 * through the aVoucher code field. It honours `payment_request` (the installment marker), so it
 * also works with payment schedules and pay links.
 */
class GiftCardPaymentMethod extends BasePaymentMethod implements InstallmentPaymentMethodInterface
{
    public function getName(): string
    {
        return GiftCardCheckout::NAME;
    }

    public function getType(): string
    {
        return '<b>' . htmlspecialchars((string) __('aVoucher::global.giftcard_method'), ENT_QUOTES) . '</b> (giftcard)';
    }

    /**
     * Off with `redeem.enabled=false` even while the method row is active. sCheckout::getPayments() does not
     * ask isActive(), so a themed list can still show the row: deactivate it too (README, Known limits).
     */
    public function isActive(): bool
    {
        try {
            $app = Container::getInstance();

            return parent::isActive() && (!$app->bound(GiftCardRedeemer::class) || $app->make(GiftCardRedeemer::class)->enabled());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Checkout calls this before it saves the order: no held card, no order. */
    public function validatePayment(array $data): bool
    {
        try {
            return (bool) self::checkout()?->hasHolds();
        } catch (\Throwable) {
            return false;
        }
    }

    public function processPayment(array $data): array|bool
    {
        $checkout = self::checkout();

        return $checkout === null
            ? ['success' => false, 'message' => (string) __('aVoucher::global.giftcard_payment_failed'), 'error_code' => GiftCardCheckout::FAILED]
            : $checkout->pay($data);
    }

    /** A form for the pay page of an order: the code field, posted to the sCommerce pay link, or to aVoucher's with sCommerce after 1.4.2. */
    public function payButton(int|string|array $data): string
    {
        try {
            $button = self::checkout()?->button($data);
        } catch (\Throwable) {
            $button = null; // no button rather than a broken page
        }

        if ($button === null) {
            return '';
        }

        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
        $action = self::optional(fn () => $button['own_link']
            // Not route(): Evolution CMS adds the friendly URL suffix to a route without parameters.
            ? rtrim((string) evo()->getConfig('site_url', '/'), '/') . '/' . GiftCardCheckout::PAY_PATH
            : route('sCommerce.payOrder', ['method' => $this->getIdentifier()]));
        $token = self::optional(static fn () => csrf_token());

        return '<form method="post" action="' . $e($action) . '" class="avoucher-giftcard-pay" autocomplete="off">'
            . ($token === '' ? '' : '<input type="hidden" name="_token" value="' . $e($token) . '">')
            . '<input type="hidden" name="order" value="' . $e($button['identifier']) . '">'
            . '<label>' . $e((string) __('aVoucher::global.giftcard_field')) . ' <input type="text" name="giftcard_code" required maxlength="64" spellcheck="false" autocapitalize="characters"></label>'
            . '<button type="submit">' . $e((string) __('aVoucher::global.giftcard_pay', ['amount' => $button['amount'], 'currency' => $button['currency']])) . '</button>'
            . '</form>';
    }

    public function defineCredentials(): array
    {
        return [];
    }

    public function defineSettings(): array
    {
        return [];
    }

    /** Test or live comes from the order's checkout context and the card, never from a mode of this row. */
    public function defineAvailableModes(): array
    {
        return [];
    }

    private static function checkout(): ?GiftCardCheckout
    {
        $app = Container::getInstance();

        return $app->bound(GiftCardCheckout::class) ? $app->make(GiftCardCheckout::class) : null;
    }

    /** A helper result, or '' where the site has no router or session (console, tests). */
    private static function optional(\Closure $value): string
    {
        try {
            return (string) $value();
        } catch (\Throwable) {
            return '';
        }
    }
}
