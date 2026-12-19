<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aVoucher\SCommerce\GiftCardPaymentMethod;
use Elcreator\aVoucher\SCommerce\OrderPay;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * `[!aVoucherOrderPay!]` on the pay or thank-you page of an order: what is due, the gift card form
 * and a button for every method that can take the rest. The order is the identifier in `&order` or in
 * the request field `order`. Always uncached. Renders `aVoucher::orderpay`, which a theme overrides
 * in `views/vendor/aVoucher/orderpay.blade.php`.
 */
final class OrderPaySnippet
{
    public const VIEW = 'aVoucher::orderpay';

    /**
     * @param OrderPay|null $pay null without sCommerce or aFina Finance
     * @param \Closure(): mixed $order the `order` field of the request
     * @param \Closure(): string $siteUrl
     * @param \Closure(): string $token the CSRF token, '' for none
     */
    public function __construct(private ?OrderPay $pay, private ViewFactory $views, private \Closure $order, private \Closure $siteUrl, private \Closure $token)
    {
    }

    /** @param array<string, mixed> $params */
    public function __invoke(array $params = []): string
    {
        if ($this->pay === null) {
            return '';
        }

        $answer = $_SESSION[OrderPayController::RESPONSE] ?? null;
        unset($_SESSION[OrderPayController::RESPONSE]);
        $message = is_array($answer) && is_string($answer['message'] ?? null) && $answer['message'] !== ''
            ? ['success' => ($answer['success'] ?? false) === true, 'message' => $answer['message']] : null;

        $due = $this->pay->due($params['order'] ?? ($this->order)());

        if ($due === null && $message === null) {
            return '';
        }

        $open = $due !== null && !$due['in_progress'];
        $giftCard = new GiftCardPaymentMethod('');

        return $this->views->make(self::VIEW, [
            'flash' => $message,
            'due' => $due === null ? null : ['amount' => $due['amount'], 'currency' => $due['currency']],
            'in_progress' => $due !== null && $due['in_progress'],
            'order' => $due === null ? '' : (string) $due['order']->getAttribute('identifier'),
            'giftcard' => $open && $giftCard->isActive() ? $giftCard->payButton((string) $due['order']->getAttribute('identifier')) : '',
            'methods' => $open ? $this->pay->methods($due['order']) : [],
            'pay_url' => rtrim(($this->siteUrl)(), '/') . '/avoucher/order/pay',
            'token' => ($this->token)(),
        ])->render();
    }
}
