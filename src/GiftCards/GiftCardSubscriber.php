<?php

namespace Elcreator\aVoucher\GiftCards;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aVoucher\Delivery\GiftCardMailer;
use Elcreator\aVoucher\Orders\OrderSource;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;

/**
 * Consumer of one environment: issues the gift cards of a fully paid order and emails them.
 *
 * A qualifying PaymentCaptured issues for the orders its allocations name, but only once the
 * order is fully paid; a partial payment is skipped (`awaiting_full_payment`). Because the shop's
 * ledger may record a gateway capture after this consumer saw it, the order's own
 * OrderCreated/OrderUpdated reporting a paid status issues as well. The events only say which
 * order; the order is always loaded from the shop. Receipts and errors carry counts and ids,
 * never a code or an email.
 */
final class GiftCardSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'avoucher';
    public const VERSION = 'v1';

    /** aFina order events (OrderIngest) whose payment status may complete an order. */
    public const ORDER_EVENTS = ['OrderCreated', 'OrderUpdated'];

    public const AWAITING = 'awaiting_full_payment';

    /**
     * Minimisation policy (K10): the order link, the ledger kind and the environment of a capture;
     * the source, id and payment status of an order event. Amounts, provider data, the execution
     * context and the order's contact and lines stay out.
     */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/environment',
            '/source', '/local_id', '/payment_status'],
        'mask' => [],
    ];

    private ?GiftCardIssuer $issuer = null;
    private ?GiftCardMailer $mailer = null;

    /**
     * @param string $environment `live` or `test`
     * @param \Closure(): GiftCardIssuer $issuer built on first use: it needs the keys
     * @param \Closure(): GiftCardMailer $mailer
     */
    public function __construct(
        private string $environment,
        private GiftCardSettings $settings,
        private OrderSource $orders,
        private \Closure $issuerFactory,
        private \Closure $mailerFactory,
    ) {
    }

    public function id(): string
    {
        return self::SOURCE . '/' . $this->environment . '/giftcards.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE, ...self::ORDER_EVENTS];
    }

    /**
     * Subscribes this consumer for its environment and installs its minimisation policy unless
     * the operator configured one for the same id.
     */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        // The whole map is written: consumer ids contain dots, which config keys would split.
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = self::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        if ($event->source === self::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (in_array($event->event_type, self::ORDER_EVENTS, true)) {
            return $this->onOrder($event);
        }

        if ($event->event_type !== PaymentCaptured::TYPE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (!array_key_exists('ledger_kind', $payload)) {
            throw self::policyMissing();
        }

        if (($payload['environment'] ?? 'live') !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if (!in_array((string) $payload['ledger_kind'], $this->settings->issueOn, true)) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_a_trigger']);
        }

        $orderIds = [];

        foreach ((array) ($payload['allocations'] ?? []) as $allocation) {
            $orderId = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($orderId !== '') {
                $orderIds[] = $orderId;
            }
        }

        return $this->issueFor($orderIds, $event->event_id, $this->notIssuing());
    }

    /** An order event: issues only when it reports a paid status, after loading the order again. */
    private function onOrder(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        if (!array_key_exists('payment_status', $payload)) {
            throw self::policyMissing();
        }

        if (($payload['environment'] ?? 'live') !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        // Ids of another order source mean nothing to the bound order provider.
        if ((string) ($payload['source'] ?? $event->source) !== $this->settings->orderSource) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        if (!$this->settings->isPaid((int) $payload['payment_status'])) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_paid']);
        }

        $orderId = (string) ($payload['local_id'] ?? $event->source_entity_id);

        return $this->issueFor($orderId === '' ? [] : [$orderId], $event->event_id, $this->notIssuing());
    }

    /** Why no new card may be issued, or null when issuing is on. */
    private function notIssuing(): ?string
    {
        return match (true) {
            !$this->settings->enabled => 'gift_cards_disabled',
            $this->settings->skus === [] => 'no_gift_card_skus',
            default => null,
        };
    }

    /**
     * @param list<string> $orderIds
     * @param string|null $skip set when issuing is off: only cards already issued are mailed, so a paid card still reaches the buyer
     */
    private function issueFor(array $orderIds, string $eventId, ?string $skip = null): DeliveryOutcome
    {
        $issued = $existing = $mailed = $awaiting = 0;
        $refusals = [];
        $unmailed = null;

        foreach ($orderIds as $orderId) {
            try {
                if ($skip !== null && !$this->hasUnmailed($orderId)) {
                    continue;
                }

                $order = $this->order($orderId);

                // The shop's ledger decides: a partial payment waits for the capture that completes it.
                if (!$this->settings->isPaid($order->paymentStatus)) {
                    $awaiting++;
                    continue;
                }

                if ($skip === null) {
                    $report = $this->issuer()->issue($order, $this->environment, $eventId);
                    $issued += $report->issued;
                    $existing += $report->existing;
                    $refusals = [...$refusals, ...$report->refusals];
                }

                $mailed += $this->settings->mail ? $this->mailer()->sendPending($order, $this->environment) : 0;
            } catch (IssueFailure $e) {
                // An address no retry helps must not keep the other orders from their cards.
                if ($e->errorCode === IssueFailure::MAIL_FAILED) {
                    $unmailed ??= $e;

                    continue;
                }

                if ($e->retryable) {
                    throw new RetryableIntegrationException($e->text(), null, $e);
                }

                $refusals[] = $e;
            }
        }

        if ($unmailed !== null) {
            throw new RetryableIntegrationException($unmailed->text(), null, $unmailed);
        }

        if ($refusals !== []) {
            $first = $refusals[0];
            $more = count($refusals) - 1;

            throw new PermanentIntegrationException(
                $first->text() . ($more > 0 ? " (+{$more} more)" : '') . " Issued {$issued}, already issued {$existing}.",
                $first->messageKey(),
                $first,
            );
        }

        if ($skip !== null && $mailed === 0) {
            return DeliveryOutcome::succeeded(['skipped' => $skip]);
        }

        if ($awaiting > 0 && $awaiting === count($orderIds)) {
            return DeliveryOutcome::succeeded(['skipped' => self::AWAITING]);
        }

        return DeliveryOutcome::succeeded(['issued' => $issued, 'existing' => $existing, 'mailed' => $mailed] + ($awaiting > 0 ? ['awaiting' => $awaiting] : []));
    }

    private static function policyMissing(): PermanentIntegrationException
    {
        return new PermanentIntegrationException(
            'MINIMISATION_POLICY_MISSING: the consumer received the observe-only view without the order link.',
            'aVoucher::global.error_minimisation_policy_missing',
        );
    }

    private function hasUnmailed(string $orderId): bool
    {
        return DB::table('avoucher_gift_cards')
            ->where(['order_source' => $this->settings->orderSource, 'order_local_id' => $orderId, 'environment' => $this->environment])
            ->whereNull('mailed_at')->exists();
    }

    private function order(string $orderId): OrderSnapshot
    {
        $provider = $this->orders->provider();

        try {
            $order = $provider->get($orderId);
        } catch (NotFoundException $e) {
            throw new IssueFailure(IssueFailure::ORDER_NOT_FOUND, "Order {$orderId} does not exist in the order source.", false, null, $e);
        } catch (\Throwable $e) {
            throw new IssueFailure(IssueFailure::ORDER_SOURCE_FAILED, "Order {$orderId} could not be read; it is retried.", true, null, $e);
        }

        if ($order->environment !== $this->environment) {
            throw new IssueFailure(IssueFailure::ENVIRONMENT_MISMATCH, "Order {$orderId} is a {$order->environment} order, the payment is {$this->environment}.");
        }

        return $order;
    }

    private function issuer(): GiftCardIssuer
    {
        return $this->issuer ??= ($this->issuerFactory)();
    }

    private function mailer(): GiftCardMailer
    {
        return $this->mailer ??= ($this->mailerFactory)();
    }
}
