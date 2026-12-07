<?php

namespace Elcreator\aVoucher\GiftCards;

/**
 * Why gift cards of an order were not issued. The code leads the delivery error; the message
 * names ids and amounts only, never a code or personal data.
 */
final class IssueFailure extends \RuntimeException
{
    public const ORDER_SOURCE_MISSING = 'ORDER_SOURCE_MISSING';
    public const ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';
    public const ORDER_SOURCE_FAILED = 'ORDER_SOURCE_FAILED';
    public const ENVIRONMENT_MISMATCH = 'ENVIRONMENT_MISMATCH';
    public const UNKNOWN_PRODUCT = 'GIFT_CARD_UNKNOWN_PRODUCT';
    public const NOT_VIRTUAL = 'GIFT_CARD_NOT_VIRTUAL';
    public const CURRENCY_MISMATCH = 'GIFT_CARD_CURRENCY_MISMATCH';
    public const ZERO_AMOUNT = 'GIFT_CARD_ZERO_AMOUNT';
    public const INVALID_QUANTITY = 'GIFT_CARD_INVALID_QUANTITY';
    public const QUANTITY_LIMIT = 'GIFT_CARD_QUANTITY_LIMIT';
    public const MAIL_FAILED = 'MAIL_FAILED';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable = false,
        public readonly ?string $lineKey = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** Translation key of the operator remedy. */
    public function messageKey(): string
    {
        return 'aVoucher::global.error_' . strtolower($this->errorCode);
    }

    /** `CODE: message [line:key]`, as the delivery error. */
    public function text(): string
    {
        return "{$this->errorCode}: {$this->getMessage()}" . ($this->lineKey !== null ? " [line:{$this->lineKey}]" : '');
    }
}
