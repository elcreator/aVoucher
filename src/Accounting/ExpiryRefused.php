<?php

namespace Elcreator\aVoucher\Accounting;

/** An expired card's liability was not released: nothing was written. The message names the card by `****-last4` only. */
final class ExpiryRefused extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
