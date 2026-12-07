<?php

namespace Elcreator\aVoucher\Codes;

/**
 * The two kinds of code on the shared engine. They never share a booking path: a gift card is
 * prepaid money (a means of payment the shop owes), a promo code is a discount.
 */
final class CodeType
{
    public const GIFT_CARD = 'gift_card';
    /** A promo code: a discount on the price before tax, never a payment. */
    public const PROMO = 'promo';

    public const ALL = [self::GIFT_CARD, self::PROMO];
}
