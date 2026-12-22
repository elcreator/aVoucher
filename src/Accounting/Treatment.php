<?php

namespace Elcreator\aVoucher\Accounting;

/**
 * How a voucher is treated in the books, as a manager approved it. aVoucher never picks one:
 * a card without an approved treatment is `unknown` and waits for a manager.
 *
 * The role of each movement and the voucher's own tax point follow from the treatment alone,
 * so a consumer can keep a redemption (a payment) apart from a discount and never book tax twice.
 * See docs/accounting.md and docs/legal-basis.md (LB-VOUCHER-SPV, LB-VOUCHER-MPV).
 */
final class Treatment
{
    public const SINGLE_PURPOSE = 'single_purpose';
    public const MULTI_PURPOSE = 'multi_purpose';
    public const PROMOTIONAL = 'promotional';
    public const CUSTOMER_CREDIT = 'customer_credit';
    public const UNKNOWN = 'unknown';

    public const KNOWN = [self::SINGLE_PURPOSE, self::MULTI_PURPOSE, self::PROMOTIONAL, self::CUSTOMER_CREDIT];
    public const ALL = [...self::KNOWN, self::UNKNOWN];

    // Movement roles for a consumer.
    public const ROLE_LIABILITY = 'liability';
    public const ROLE_PAYMENT = 'payment';
    public const ROLE_DISCOUNT = 'discount';
    public const ROLE_RELEASE = 'release';
    public const ROLE_MEMO = 'memo';
    public const ROLE_REVIEW = 'review';

    public static function valid(string $treatment): bool
    {
        return in_array($treatment, self::ALL, true);
    }

    /**
     * When the voucher itself is taxed: `issue` (single-purpose), `redemption` (multi-purpose),
     * `none` (no consideration of its own: the order's lines carry the tax), null while unknown.
     */
    public static function taxPoint(string $treatment): ?string
    {
        return match ($treatment) {
            self::SINGLE_PURPOSE => 'issue',
            self::MULTI_PURPOSE => 'redemption',
            self::PROMOTIONAL, self::CUSTOMER_CREDIT => 'none',
            default => null,
        };
    }

    public static function role(string $treatment, string $kind): string
    {
        if (!in_array($treatment, self::KNOWN, true)) {
            return self::ROLE_REVIEW;
        }

        if ($kind === Movement::OPENING || $kind === Movement::CLASSIFICATION) {
            return self::ROLE_MEMO;
        }

        if ($treatment === self::PROMOTIONAL) {
            // Nothing was paid for it, so using it lowers the price instead of paying it.
            return $kind === Movement::REDEMPTION ? self::ROLE_DISCOUNT : self::ROLE_MEMO;
        }

        return match ($kind) {
            Movement::ISSUE, Movement::RESTORATION, Movement::REINSTATEMENT => self::ROLE_LIABILITY,
            Movement::REDEMPTION => self::ROLE_PAYMENT,
            default => self::ROLE_RELEASE,
        };
    }
}
