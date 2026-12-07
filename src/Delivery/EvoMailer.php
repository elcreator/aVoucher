<?php

namespace Elcreator\aVoucher\Delivery;

/**
 * Sends through Evolution CMS's own mail settings (`evo()->sendmail()`, PHPMailer, a fresh
 * mailer per message), without the Event Log entry that would keep the codes.
 */
final class EvoMailer implements MailerInterface
{
    public function send(string $to, string $subject, string $html): void
    {
        try {
            $sent = EvoMailLogGuard::quietly(static fn () => evo()->sendmail(['to' => $to, 'subject' => $subject, 'body' => $html]));
        } catch (\Throwable $e) {
            throw new \RuntimeException('The mail system refused the message.', 0, $e);
        }

        if ($sent !== true) {
            throw new \RuntimeException('The mail system refused the message.');
        }
    }
}
