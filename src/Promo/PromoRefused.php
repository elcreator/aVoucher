<?php

namespace Elcreator\aVoucher\Promo;

/**
 * A promo code that cannot be used (any more). Thrown by the order hook to stop an order before
 * it is saved, so a customer is never silently charged more than the discount they were shown:
 * sCommerce answers checkout and quick orders with the message.
 */
final class PromoRefused extends \InvalidArgumentException
{
    /** @param bool $atOrder the order was being placed: the message says it was not */
    public function __construct(public readonly string $errorCode, bool $atOrder = false)
    {
        $reason = (string) __(self::messageKey($errorCode));
        parent::__construct($atOrder ? (string) __('aVoucher::global.promo_order_refused', ['reason' => $reason]) : $reason);
    }

    public static function messageKey(string $errorCode): string
    {
        return 'aVoucher::global.' . strtolower($errorCode);
    }
}
