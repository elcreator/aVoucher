<?php

namespace Elcreator\aVoucher\Delivery;

use EvolutionCMS\Mail;

/**
 * Evolution CMS 3.5.8+ writes every accepted mail, body and addresses included, to the manager
 * Event Log. A gift card email carries the clear codes, so it is sent with that entry suppressed
 * through the same guard Mail uses against recursion. Never instantiated.
 */
final class EvoMailLogGuard extends Mail
{
    /**
     * @template T
     * @param callable(): T $send
     * @return T
     */
    public static function quietly(callable $send): mixed
    {
        $previous = self::$loggingMailSentEvent;
        self::$loggingMailSentEvent = true;

        try {
            return $send();
        } finally {
            self::$loggingMailSentEvent = $previous;
        }
    }

    /** Whether a mail sent now would be logged; for tests. */
    public static function logging(): bool
    {
        return !self::$loggingMailSentEvent;
    }
}
