<?php

namespace Elcreator\aVoucher\Delivery;

interface MailerInterface
{
    /**
     * Sends one HTML message to one address.
     *
     * @throws \RuntimeException when the message was not handed to the mail system
     */
    public function send(string $to, string $subject, string $html): void;
}
