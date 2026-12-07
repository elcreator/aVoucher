<?php

namespace Elcreator\aVoucher\Hooks;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Hooks\SoftEvents;

/**
 * The string event `aVoucher.CodeRejected {kind, reason, ip, at}`, fired when a gift card or promo
 * code entry is refused, for a security or analytics package (aAnalytics) to spot code guessing.
 * It never carries the code, any part of it or anything else the customer typed. Without listeners
 * nothing happens; a listener that throws never changes the answer to the customer.
 */
final class CodeRejected
{
    public const EVENT = 'aVoucher.CodeRejected';

    public const GIFT_CARD = 'giftcard';
    public const PROMO = 'promo';

    /** Too many failed entries from this session or IP; the code was not judged. */
    public const RATE_LIMITED = 'rate_limited';
    /** No usable code of this kind: unknown, voided or expired. The entries a guessing client makes. */
    public const UNKNOWN = 'unknown';
    /** No checkout session to hold the code for. */
    public const NO_SESSION = 'no_session';
    /** A promo code whose promotion is not running or that is used up. */
    public const UNAVAILABLE = 'unavailable';

    /** @param string $ip the client IP as the limiter counts it (from the request), '' when unknown */
    public static function fire(string $kind, string $reason, string $ip): void
    {
        // aFina before K30 has no soft events, and then nobody listens either.
        if (!class_exists(SoftEvents::class) || !SoftEvents::hasListeners(self::EVENT)) {
            return;
        }

        SoftEvents::fire(self::EVENT, [
            'kind' => $kind,
            'reason' => $reason,
            'ip' => $ip === '' ? null : $ip,
            'at' => Timestamp::format(Carbon::now()),
        ]);
    }

    /** The reason of a refusal code without a finer one: `GIFTCARD_NO_BALANCE` is `no_balance`. */
    public static function reason(string $errorCode): string
    {
        return strtolower((string) preg_replace('/^(GIFTCARD|PROMO)_/', '', $errorCode));
    }
}
