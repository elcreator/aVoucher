<?php

namespace Elcreator\aVoucher\Privacy;

use Elcreator\aFina\Commerce\OrderSnapshot;

/**
 * Reads the optional recipient of an order's gift cards from configured checkout contact
 * fields (sCommerce `user_info`). Order lines carry no recipient data, so one recipient applies
 * to all cards of the order. Bind your own subclass to read it elsewhere.
 */
class RecipientResolver
{
    /** @param array{name?: string, email?: string, message?: string} $fields contact keys */
    public function __construct(private array $fields = [])
    {
    }

    public function fromOrder(OrderSnapshot $order): ?Recipient
    {
        $value = fn (string $field): ?string => isset($this->fields[$field]) && is_scalar($order->contact[$this->fields[$field]] ?? null)
            ? (string) $order->contact[$this->fields[$field]]
            : null;

        $recipient = new Recipient($value('name'), $value('email'), $value('message'));

        return $recipient->isEmpty() ? null : $recipient;
    }
}
