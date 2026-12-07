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

/**
 * Consumer of one environment: a qualifying PaymentCaptured issues the gift cards of the orders
 * its allocations name and emails them. The payment event only says which order; the order is
 * always loaded from the shop. Receipts and errors carry counts and ids, never a code or an email.
 */
final class GiftCardSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'avoucher';
    public const VERSION = 'v1';

    /**
     * Minimisation policy (K10): the order link, the ledger kind (only full payments issue) and
     * the environment. Amounts, provider data and the execution context stay out.
     */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/environment'],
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
        return [PaymentCaptured::TYPE];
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

        if ($event->source === self::SOURCE || $event->event_type !== PaymentCaptured::TYPE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if (!array_key_exists('ledger_kind', $payload)) {
            throw new PermanentIntegrationException(
                'MINIMISATION_POLICY_MISSING: the consumer received the observe-only view without the order link.',
                'aVoucher::global.error_minimisation_policy_missing',
            );
        }

        if (($payload['environment'] ?? 'live') !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if (!in_array((string) $payload['ledger_kind'], $this->settings->issueOn, true)) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_a_trigger']);
        }

        if ($this->settings->skus === []) {
            return DeliveryOutcome::succeeded(['skipped' => 'no_gift_card_skus']);
        }

        $issued = $existing = $mailed = 0;
        $refusals = [];

        foreach ((array) ($payload['allocations'] ?? []) as $allocation) {
            $orderId = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($orderId === '') {
                continue;
            }

            try {
                $order = $this->order($orderId);
                $report = $this->issuer()->issue($order, $this->environment, $event->event_id);
                $issued += $report->issued;
                $existing += $report->existing;
                $refusals = [...$refusals, ...$report->refusals];
                $mailed += $this->settings->mail ? $this->mailer()->sendPending($order, $this->environment) : 0;
            } catch (IssueFailure $e) {
                if ($e->retryable) {
                    throw new RetryableIntegrationException($e->text(), null, $e);
                }

                $refusals[] = $e;
            }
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

        return DeliveryOutcome::succeeded(['issued' => $issued, 'existing' => $existing, 'mailed' => $mailed]);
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
