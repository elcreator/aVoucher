<?php

namespace AvoucherTests\Fake;

use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
use Seiger\sCommerce\Interfaces\OfflineSettlementPaymentMethodInterface;
use Seiger\sCommerce\Payment\BasePaymentMethod;

/** A method that only takes the whole order and answers true. */
class WholeOrderMethod extends BasePaymentMethod
{
    public function getName(): string
    {
        return 'whole';
    }

    public function getType(): string
    {
        return $this->getName();
    }

    public function payButton(int|string|array $data): string
    {
        return '';
    }

    public function validatePayment(array $data): bool
    {
        return true;
    }

    public function processPayment(array $data): array|bool
    {
        return true;
    }

    public function defineSettings(): array
    {
        return [];
    }

    public function defineCredentials(): array
    {
        return [];
    }
}

/** Settled by the shop later, as sCommerce's cash and bank transfer. */
class CashMethod extends WholeOrderMethod implements OfflineSettlementPaymentMethodInterface
{
    public function getName(): string
    {
        return 'cash';
    }
}

/** A gateway method that takes the amount it is given, in EUR only, as aFina's methods do. */
class GatewayMethod extends WholeOrderMethod implements InstallmentPaymentMethodInterface
{
    /** @var list<array<string, mixed>> the payment requests it was asked for */
    public static array $asked = [];

    /** A closure runs while the payment is being opened. */
    public static array|\Throwable|\Closure $answer = [];

    public function getName(): string
    {
        return 'gate';
    }

    public function validatePayment(array $data): bool
    {
        return ($data['currency'] ?? '') === 'EUR';
    }

    public function processPayment(array $data): array|bool
    {
        self::$asked[] = $data['payment_request'];

        $answer = self::$answer instanceof \Closure ? (self::$answer)() : self::$answer;

        return $answer instanceof \Throwable ? throw $answer : $answer;
    }
}
