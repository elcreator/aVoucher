<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Interfaces\OfflineSettlementPaymentMethodInterface;
use Seiger\sCommerce\Interfaces\PaymentMethodInterface;
use Seiger\sCommerce\Models\sPaymentMethod;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;

/**
 * Paying a placed order with a gift card, and its rest with another method than the order's own.
 *
 * The pay link of sCommerce after 1.4.2 takes only the method saved in the order and passes no
 * field of the request on, so neither works through it. A gift card is debited here and leaves the
 * saved method alone. For another method the saved one is changed under the order lock, then
 * sCommerce's own pay link code runs with all its checks. sCommerce 1.4.2 takes any method: there
 * the request goes straight to it and the order is not touched.
 */
final class OrderPay
{
    public const METHOD_UNAVAILABLE = 'ORDER_PAY_METHOD_UNAVAILABLE';
    public const IN_PROGRESS = 'ORDER_PAY_IN_PROGRESS';
    public const FAILED = 'ORDER_PAY_FAILED';

    /**
     * In `payment_info` while a method change is being paid: `from`, the method to go back to; `after`, the newest aFina
     * payment then; `attempts`, each running request as [token, method key], oldest first. It only decides what a
     * refused attempt leaves behind and refuses nothing, so one left over after a crash does no harm.
     */
    private const SWITCH = 'avoucher_switch';

    /**
     * @param \Closure(string, array<string, mixed>): array<string, mixed> $payOrder sCheckout::payOrder()
     * @param \Closure(\Closure): array<string, mixed> $scope runs the work as one storefront change for sCommerce's order events
     */
    public function __construct(
        private PayableOrders $orders,
        private GiftCardCheckout $checkout,
        private LoggerInterface $logger,
        private \Closure $payOrder,
        private \Closure $scope,
    ) {
    }

    /** @return array<string, mixed> the answer of the gift card method */
    public function giftCard(mixed $identifier, #[\SensitiveParameter] mixed $code): array
    {
        if (!(new GiftCardPaymentMethod(''))->isActive()) {
            return self::refusal(self::METHOD_UNAVAILABLE);
        }

        $order = $this->orders->find($identifier);

        if ($order === null) {
            return self::refusal(GiftCardCheckout::ORDER_NOT_FOUND, 404);
        }

        // aFina's locked read may still leave a part for the card: the capture asks it under the order lock.
        if ($this->orders->savedMethodOnly() && !$this->orders->lockedRead() && $this->orders->moneyOnItsWay($order)) {
            return self::refusal(self::IN_PROGRESS, 409);
        }

        $result = ($this->scope)(fn (): array => $this->checkout->pay(['order' => $identifier, 'giftcard_code' => $code]));

        // Submitted after the check above: the capture found it under the order lock.
        if (($result['error_code'] ?? null) === self::IN_PROGRESS) {
            return self::refusal(self::IN_PROGRESS, 409);
        }

        return ($result['success'] ?? false) === true
            ? $result + ['message' => (string) __('aVoucher::global.order_pay_giftcard_done', ['amount' => $result['giftcard']['paid'], 'currency' => $result['giftcard']['currency']])]
            : $result;
    }

    /**
     * @param array<string, mixed> $data the request: `order`, and whatever sCommerce 1.4.2 hands to the method
     * @return array<string, mixed> the answer of the sCommerce pay link
     */
    public function other(mixed $method, array $data): array
    {
        if (!is_string($method) || $method === '') {
            return self::refusal(self::METHOD_UNAVAILABLE);
        }

        if (!$this->orders->savedMethodOnly()) {
            return self::done($this->pay($method, $data));
        }

        $order = $this->orders->find($data['order'] ?? null);

        return $order === null ? self::refusal(GiftCardCheckout::ORDER_NOT_FOUND, 404) : self::done(($this->scope)(fn (): array => $this->switchAndPay($order, $method)));
    }

    /**
     * The online methods the rest of an order may be paid with, besides gift cards.
     *
     * @return list<array{key: string, title: string}>
     */
    public function methods(Model $order): array
    {
        $methods = [];

        foreach (sPaymentMethod::active()->orderBy('position')->get() as $row) {
            $method = $this->method($row->name . $row->identifier);

            if ($method !== null && $this->accepts($method, $order)) {
                $title = trim($method->getTitle());
                $methods[] = ['key' => $method->getIdentifier(), 'title' => $title === '' ? $method->getName() : $title];
            }
        }

        return $methods;
    }

    /**
     * What the pay page shows for an order; null when it is unknown, another customer's or nothing is due.
     *
     * @return array{order: Model, in_progress: bool, amount: string, currency: string}|null
     */
    public function due(mixed $identifier): ?array
    {
        $order = $this->orders->find($identifier);

        if ($order === null || $this->orders->dueMinor($order) <= 0) {
            return null;
        }

        $installment = PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order));

        if ($installment === null || !PaymentSchedule::isDue($installment, $order)) {
            return null;
        }

        $request = PaymentSchedule::paymentRequest($order, $installment);
        $currency = (string) $request['currency'];

        return ['order' => $order, 'in_progress' => $this->orders->savedMethodOnly() && $this->orders->moneyOnItsWay($order),
            'amount' => SCommerceLedger::money($request['amount'], $currency)->toDecimalString(), 'currency' => $currency];
    }

    /** @return array<string, mixed> */
    private function switchAndPay(Model $order, string $key): array
    {
        try {
            $switch = $this->switchMethod($order, $key);
        } catch (FinanceException $e) {
            // aFina could not lock the order's money, e.g. before its migrations ran.
            $this->logger->warning('aVoucher could not change the payment method of a sCommerce order.', ['order' => (string) $order->getKey(), 'exception' => $e::class]);

            return self::refusal(self::FAILED);
        }

        if (!$switch['success']) {
            return $switch;
        }

        // After the commit: the method may reserve the payment in a transaction of its own and call its provider.
        $result = $this->pay($key, ['order' => (string) $order->getAttribute('identifier')]);

        if ($switch['token'] !== null) {
            $this->settle($order, $key, $switch['token'], ($result['success'] ?? false) === true);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function switchMethod(Model $order, string $key): array
    {
        // Everything is read again under the order lock: it may have been paid or cancelled since the request.
        return DB::transaction(function () use ($order, $key): array {
            $locked = $this->orders->lock($order);

            if ($locked === null || $this->orders->dueMinor($locked) <= 0) {
                return self::refusal(GiftCardCheckout::NOTHING_DUE, 409);
            }

            // The method takes what sCommerce asks, not a part of it: anything on its way, or unknown, refuses.
            if ($this->orders->comingMinor($locked, strtoupper((string) $locked->getAttribute('currency'))) !== 0) {
                return self::refusal(self::IN_PROGRESS, 409);
            }

            $method = $this->method($key);

            if ($method === null || !$this->accepts($method, $locked)) {
                return self::refusal(self::METHOD_UNAVAILABLE);
            }

            $info = self::info($locked);
            $saved = $info['method'] ?? null;
            $switch = self::runningSwitch($info);
            $token = null;

            // Also when another running attempt saved this method already: its failure must not take the method from this one.
            if ($saved !== $key || $switch !== null) {
                $token = bin2hex(random_bytes(8));
                $switch ??= ['from' => is_string($saved) ? $saved : null, 'after' => $this->orders->newestPayment($locked), 'attempts' => []];
                $switch['attempts'][] = [$token, $key];
                $this->save($locked, $key, $switch);
            }

            if ($saved !== $key) {
                $this->logger->info('aVoucher changed the payment method of a sCommerce order its customer pays.', [
                    'order' => (string) $locked->getKey(), 'from' => $saved, 'to' => $key]);
            }

            return ['success' => true, 'token' => $token];
        });
    }

    /** @return array<string, mixed> */
    private function pay(string $key, array $data): array
    {
        try {
            return ($this->payOrder)($key, $data);
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not open the payment of a sCommerce order.', ['method' => $key, 'exception' => $e::class]);

            return self::refusal(self::FAILED);
        }
    }

    /**
     * Ends an attempt. The order keeps the method of the newest attempt that opened its payment or still runs;
     * when all were refused it gets back the method it had, e.g. cash on delivery.
     */
    private function settle(Model $order, string $key, string $token, bool $opened): void
    {
        try {
            DB::transaction(function () use ($order, $key, $token, $opened): void {
                $locked = $this->orders->lock($order);
                $info = $locked === null ? [] : self::info($locked);
                $switch = self::runningSwitch($info);
                $position = $switch === null ? false : array_search($token, array_column($switch['attempts'], 0), true);

                // A newer attempt opened its payment, or the method was changed elsewhere, e.g. in the Manager.
                if ($position === false) {
                    return;
                }

                if ($opened) {
                    $switch = ['from' => $key, 'after' => $this->orders->newestPayment($locked), 'attempts' => array_slice($switch['attempts'], $position + 1)];
                } else {
                    array_splice($switch['attempts'], $position, 1);
                }

                if ($switch['attempts'] !== []) {
                    $this->save($locked, end($switch['attempts'])[1], $switch);

                    return;
                }

                // A payment opened meanwhile through the sCommerce pay link, or one whose outcome is unknown, may still bring money.
                $keep = !$opened && $this->orders->openedSince($locked, $switch['after']);
                $this->save($locked, $keep ? $info['method'] : $switch['from']);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not settle the payment method of a sCommerce order.', ['order' => (string) $order->getKey(), 'exception' => $e::class]);
        }
    }

    /**
     * The method change being paid, unless the saved method is no longer the one its newest attempt chose.
     *
     * @param array<string, mixed> $info
     * @return array{from: ?string, after: ?string, attempts: non-empty-list<array{string, string}>}|null
     */
    private static function runningSwitch(array $info): ?array
    {
        $switch = $info[self::SWITCH] ?? null;

        return is_array($switch) && ($switch['attempts'] ?? []) !== [] && end($switch['attempts'])[1] === ($info['method'] ?? null) ? $switch : null;
    }

    /** Only the method and the running change: the schedule and what earlier attempts stored stay, so a payment begun before is still known. */
    private function save(Model $locked, ?string $key, ?array $switch = null): void
    {
        $info = self::info($locked);
        unset($info['method'], $info[self::SWITCH]);
        $info = $key === null ? $info : ['method' => $key] + $info;
        $locked->setAttribute('payment_info', $switch === null ? $info : $info + [self::SWITCH => $switch]);
        $locked->save();
    }

    /** An enabled online method by its checkout key, as sCommerce registers it; gift cards are debited by giftCard() instead. */
    private function method(string $key): ?PaymentMethodInterface
    {
        $rows = sPaymentMethod::active()->get()->filter(static fn (sPaymentMethod $row): bool => $row->name . $row->identifier === $key);
        $row = $rows->count() === 1 ? $rows->first() : null;

        // Cash and bank transfer open no payment: the pay link of 1.4.2 fails for them, and a placed order does not become cash on delivery here.
        if ($row === null || $row->name === GiftCardCheckout::NAME || !is_a((string) $row->class, PaymentMethodInterface::class, true)
            || is_a((string) $row->class, OfflineSettlementPaymentMethodInterface::class, true)) {
            return null;
        }

        try {
            $method = new ($row->class)((string) $row->identifier);

            return $method->getIdentifier() === $key && $method->isActive() ? $method : null;
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not load a sCommerce payment method.', ['method' => $key, 'exception' => $e::class]);

            return null;
        }
    }

    /** Once part of the order is paid or reserved, or it has a schedule, only a method that takes a given amount fits. */
    private function accepts(PaymentMethodInterface $method, Model $order): bool
    {
        $summary = (new PaymentFlow())->summary($order);

        if (!PaymentSchedule::supports($method) && (PaymentSchedule::of($order) || $summary->allocatedMinor() > 0)) {
            return false;
        }

        $next = PaymentSchedule::nextPayment($order, $summary);

        try {
            return $next !== null && PaymentSchedule::isDue($next, $order) && $method->validatePayment($order->toArray());
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private static function info(Model $order): array
    {
        $info = $order->getAttribute('payment_info');

        return is_array($info) ? $info : [];
    }

    /** A method that needs no payment page may answer without a message. */
    private static function done(array $result): array
    {
        return ($result['success'] ?? false) === true && !isset($result['message']) && !isset($result['redirectTo'])
            ? $result + ['message' => (string) __('aVoucher::global.order_pay_done')]
            : $result;
    }

    /** @return array<string, mixed> */
    private static function refusal(string $error, int $code = 422): array
    {
        return ['success' => false, 'message' => (string) __('aVoucher::global.' . strtolower($error)), 'error_code' => $error, 'code' => $code];
    }
}
