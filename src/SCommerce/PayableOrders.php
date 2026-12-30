<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSummary;

/**
 * Which sCommerce orders may still take money, and from whom. With sCommerce 1.4.2 that is what the
 * ledger leaves open. Its successor collects nothing for closed, refunded or disputed orders and its pay
 * link checks the customer; aVoucher pays such orders through its own links, so the same rules are here.
 */
final class PayableOrders
{
    /** Order payment statuses (sOrder::PAYMENT_STATUS_*) for which sCommerce after 1.4.2 takes no payment. */
    private const CLOSED = ['PAID', 'REFUND_REQUESTED', 'REFUNDED', 'PARTIALLY_REFUNDED', 'DISPUTED', 'PENDING_VERIFICATION'];

    private bool $lockedRead;

    /**
     * @param class-string<Model> $orderModel
     * @param \Closure(): int $webUser the logged-in web user's id, 0 for a guest
     * @param bool|null $lockedRead whether aFina has PaymentQueries::onItsWay(); null: ask it
     */
    public function __construct(private string $orderModel, private PaymentQueries $payments, private \Closure $webUser, ?bool $lockedRead = null)
    {
        $this->lockedRead = $lockedRead ?? method_exists($payments, 'onItsWay');
    }

    /** Whether comingMinor() is aFina's locked read, which knows amounts, rather than moneyOnItsWay(). */
    public function lockedRead(): bool
    {
        return $this->lockedRead;
    }

    /** sCommerce after 1.4.2: its pay link takes only the method saved in the order and drops all other fields. */
    public function savedMethodOnly(): bool
    {
        return method_exists($this->orderModel, 'allowsPaymentCollection');
    }

    /** The order of an opaque identifier, as the pay link finds it: an account order only for its own customer. */
    public function find(mixed $identifier): ?Model
    {
        if (!is_string($identifier) || $identifier === '' || strlen($identifier) > 128 || preg_match('/[\x00-\x20\x7f]/', $identifier)) {
            return null;
        }

        $orders = $this->query()->where('identifier', $identifier)->limit(2)->get();
        $order = $orders->count() === 1 ? $orders->first() : null;

        // A case-insensitive collation also finds another spelling of the identifier.
        return $order !== null && $order->getAttribute('identifier') === $identifier && $order->getAttribute('deleted_at') === null && $this->mine($order) ? $order : null;
    }

    /** A guest order belongs to whoever has its identifier. */
    public function mine(Model $order): bool
    {
        $owner = (int) ($order->getAttributes()['user_id'] ?? 0);

        return $owner === 0 || $owner === ($this->webUser)();
    }

    /** The order row, locked: call it in a transaction. Null when the order is gone or deleted. */
    public function lock(Model $order): ?Model
    {
        $locked = $this->query()->whereKey($order->getKey())->lockForUpdate()->first();

        return $locked === null || $locked->getAttribute('deleted_at') !== null ? null : $locked;
    }

    /** What may still be collected for the order in its stored state, in minor units. */
    public function dueMinor(Model $order): int
    {
        $summary = (new PaymentFlow())->summary($order);

        if (!$this->savedMethodOnly()) {
            return self::collectible($summary);
        }

        $status = (int) ($order->getAttributes()['payment_status'] ?? 0);
        $closed = array_map(static fn (string $name): int => (int) constant($order::class . '::PAYMENT_STATUS_' . $name), self::CLOSED);
        // A partly paid or authorized order without ledger rows: how much was received is unknown.
        $unknown = ($status === (int) $order::PAYMENT_STATUS_PARTIALLY_PAID && $summary->capturedMinor === 0)
            || ($status === (int) $order::PAYMENT_STATUS_AUTHORIZED && $summary->authorizedMinor === 0);

        return in_array($status, $closed, true) || $unknown || $summary->refundedMinor > 0 || $summary->disputed || $summary->unresolvedLegacyRefunds > 0
            ? 0
            : self::collectible($summary);
    }

    /** What a new payment may take: dueMinor() without the money other payments have authorized or begun in the ledger. */
    public function receivableMinor(Model $order): int
    {
        $summary = (new PaymentFlow())->summary($order);

        return max(0, $this->dueMinor($order) - $summary->authorizedMinor - $summary->pendingMinor);
    }

    /** sCommerce after 1.4.2 collects nothing for a closed order; 1.4.2 knows only the open balance. */
    public static function collectible(PaymentSummary $summary): int
    {
        return method_exists($summary, 'collectibleMinor') ? $summary->collectibleMinor() : $summary->outstandingMinor();
    }

    /**
     * Whether an aFina payment of the order was finished by the customer and its money is on the way
     * (e.g. a submitted SEPA debit). aFina never replaces such a payment, so nothing else is collected
     * meanwhile. A payment page only opened does not count: aFina keeps it and records late money.
     */
    public function moneyOnItsWay(Model $order): bool
    {
        $pending = [];

        foreach ($this->payments($order) as $payment) {
            if ($payment->status === PaymentStatus::PENDING) {
                $pending[] = $payment;
            }
        }

        $ids = array_map(static fn ($payment): string => $payment->id, $pending);

        foreach (array_unique(array_map(static fn ($payment): string => $payment->connectionId, $pending)) as $connection) {
            for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
                $page = $this->payments->pending($connection, 0, PaymentStatus::PROCESSING, PaymentQueries::MAX_LIMIT, $offset);

                foreach ($page as $payment) {
                    if (in_array($payment->id, $ids, true)) {
                        return true;
                    }
                }

                if (count($page) < PaymentQueries::MAX_LIMIT) {
                    break;
                }
            }
        }

        return false;
    }

    /**
     * What is on its way for the locked order in minor units: payments the customer submitted and captures the shop's
     * ledger does not show yet (PaymentQueries::onItsWay()). Null when a part of it is unknown or in another currency.
     * Call it in the transaction that takes the money, after lock() and before locking rows of your own: aFina keeps
     * the order's money locked until the commit. An older aFina without that read: null while moneyOnItsWay(), else 0.
     */
    public function comingMinor(Model $locked, string $currency): ?int
    {
        if (!$this->lockedRead) {
            return $this->moneyOnItsWay($locked) ? null : 0;
        }

        return $this->payments->onItsWay(new OrderIdentity(GiftCardCheckout::environment($locked), GiftCardCheckout::ORDER_SOURCE, (string) $locked->getKey()))
            ->minor($currency);
    }

    /**
     * What a gift card may take of the locked order: what is receivable without the money on its way; nothing while a part of
     * that is unknown. With sCommerce 1.4.2 nothing while any other payment of the order is pending, whatever its amount.
     * Call it where comingMinor() may be called.
     */
    public function cardMinor(Model $locked, string $currency): int
    {
        $receivable = $this->receivableMinor($locked);

        if ($receivable <= 0 || (!$this->savedMethodOnly() && $this->pendingInShop($locked))) {
            return 0;
        }

        $coming = $this->comingMinor($locked, $currency);

        return $coming === null || ($coming > 0 && !$this->savedMethodOnly()) ? 0 : max(0, $receivable - $coming);
    }

    /** Whether the sCommerce ledger shows a payment of the order that has neither succeeded nor failed. */
    public function pendingInShop(Model $order): bool
    {
        return (new PaymentFlow())->summary($order)->pendingMinor > 0;
    }

    /** The id of the order's newest aFina payment; null when it has none. */
    public function newestPayment(Model $order): ?string
    {
        foreach ($this->payments($order) as $payment) {
            return $payment->id;
        }

        return null;
    }

    /** Whether the order got an aFina payment after the given one (null: any) that has not failed, so it may still bring money. */
    public function openedSince(Model $order, ?string $newest): bool
    {
        foreach ($this->payments($order) as $payment) {
            if ($payment->id === $newest) {
                return false;
            }

            if ($payment->status !== PaymentStatus::FAILED) {
                return true;
            }
        }

        return false;
    }

    /** @return \Generator<int, PaymentRecord> newest first, so a payment opened meanwhile can only repeat one on the next page, never hide one */
    private function payments(Model $order): \Generator
    {
        for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
            $page = $this->payments->forOrder((string) $order->getKey(), GiftCardCheckout::environment($order), GiftCardCheckout::ORDER_SOURCE,
                limit: PaymentQueries::MAX_LIMIT, offset: $offset);

            foreach ($page as $payment) {
                yield $payment;
            }

            if (count($page) < PaymentQueries::MAX_LIMIT) {
                return;
            }
        }
    }

    private function query(): \Illuminate\Database\Eloquent\Builder
    {
        return (new $this->orderModel())->newQuery();
    }
}
