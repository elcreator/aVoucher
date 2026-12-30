<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Accounting\Treatment;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Redemption\Capture;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\Hold;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;

/**
 * What the gift card payment method does: pays an sCommerce order from the session's held cards.
 *
 * Each card's payment is an aFina Finance capture of the internal source `giftcard` (one
 * PaymentCaptured) and one `captured` row of the sCommerce payments ledger, provider
 * `giftcard-live` / `giftcard-test` as aFina's ledger consumer keys it, providerRef the redemption
 * id; both are written in the debit's transaction, so the consumer finds the row and adds none.
 * No pending or authorized row is ever written: holds live in aVoucher's own tables, so an
 * abandoned checkout leaves nothing in the ledger that would count as allocated money. The rest,
 * if any, is paid by another method through its pay link, which sCommerce asks only for the unpaid rest.
 */
final class GiftCardCheckout
{
    public const NAME = aVoucherServiceProvider::PAYMENT_SOURCE;
    /** Ledger provider of live card payments written before 0.4.0; their refunds keep it. */
    public const LEGACY_LIVE_PROVIDER = 'giftcard';
    public const ORDER_SOURCE = 'scommerce';
    /** aVoucher's own pay link for a code entered on an order's pay page, below the site URL. */
    public const PAY_PATH = 'avoucher/order/giftcard';

    public const REQUIRED = 'GIFTCARD_REQUIRED';
    public const ORDER_NOT_FOUND = 'GIFTCARD_ORDER_NOT_FOUND';
    public const NOTHING_DUE = 'GIFTCARD_NOTHING_DUE';
    public const REQUEST_INVALID = 'GIFTCARD_PAYMENT_REQUEST_INVALID';
    public const FAILED = 'GIFTCARD_PAYMENT_FAILED';

    private const KINDS = ['deposit', 'final'];

    /** @param class-string<Model> $orderModel */
    public function __construct(
        private string $orderModel,
        private GiftCardRedeemer $redeemer,
        private GiftCardBalance $balance,
        private RedeemSettings $settings,
        private LoggerInterface $logger,
        private InternalPayments $payments,
        private PayableOrders $payable,
    ) {
    }

    /** Ledger namespace of an order environment, as aFina's sCommerce ledger consumer writes it. */
    public static function provider(string $environment): string
    {
        return SCommerceLedger::provider(self::NAME, $environment === CodeRepository::LIVE ? CodeRepository::LIVE : CodeRepository::TEST);
    }

    /** Ledger provider of a redemption's payment row: the current key, or the legacy one if the row was written under it. */
    public static function paymentProvider(string $redemptionUuid, string $environment): string
    {
        $provider = self::provider($environment);

        if ($environment !== CodeRepository::LIVE || (new PaymentFlow())->findByProviderRef($provider, $redemptionUuid) !== null) {
            return $provider;
        }

        return (new PaymentFlow())->findByProviderRef(self::LEGACY_LIVE_PROVIDER, $redemptionUuid) !== null ? self::LEGACY_LIVE_PROVIDER : $provider;
    }

    /** The order's stored checkout environment: no context is live, any other stored value test (as sCommerce). */
    public static function environment(Model $order): string
    {
        $meta = $order->getAttributes()['meta'] ?? null;
        $meta = is_string($meta) ? json_decode($meta, true) : $meta;
        $context = is_array($meta) && is_array($meta['integration'] ?? null) ? $meta['integration'] : null;

        return $context === null || ($context['environment'] ?? null) === CodeRepository::LIVE ? CodeRepository::LIVE : CodeRepository::TEST;
    }

    /** Whether the session holds a card: the method refuses before sCommerce saves an order otherwise. */
    public function hasHolds(): bool
    {
        return $this->redeemer->holds() !== [];
    }

    /**
     * `processPayment()`, from checkout (`processOrder`) and from pay links (`payOrder`, which may
     * send `giftcard_code`). The amount comes only from the server: `payment_request`, else the
     * unpaid rest from the ledger. Never throws. The result is merged into the order's
     * `payment_info`, so it carries ids, the last 4 characters and amounts only.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function pay(array $data): array
    {
        try {
            return $this->attempt($data);
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not pay a sCommerce order by gift card.', ['exception' => $e::class]);

            return self::refusal(self::FAILED);
        }
    }

    /**
     * What the pay button needs: the order identifier while something is due, else null.
     *
     * @return array{identifier: string, amount: string, currency: string, own_link: bool}|null
     */
    public function button(int|string|array $data): ?array
    {
        if ($this->redeemer->releaseWhenDisabled()) {
            return null;
        }

        $order = is_int($data) ? $this->open($this->orders()->whereKey($data)->first()) : $this->order(is_array($data) ? $data : ['identifier' => $data]);
        $mine = $order !== null && (!$this->payable->savedMethodOnly() || $this->payable->mine($order));
        $request = $mine ? $this->request($order, is_array($data) ? $data : []) : null;

        return is_array($request)
            ? ['identifier' => (string) $order->getAttribute('identifier'), 'amount' => (new Money($request['minor'], $request['currency']))->toDecimalString(), 'currency' => $request['currency'],
                // sCommerce after 1.4.2 drops the code sent to its pay link and takes only the order's saved method there.
                'own_link' => $this->payable->savedMethodOnly()]
            : null;
    }

    private function attempt(array $data): array
    {
        $order = $this->order($data);

        if ($order === null) {
            return self::refusal(self::ORDER_NOT_FOUND);
        }

        $request = $this->request($order, $data);

        if (is_string($request)) {
            return $request === OrderPay::IN_PROGRESS ? $this->inProgress() : self::refusal($request);
        }

        $code = $data['giftcard_code'] ?? null;

        if (is_string($code) && trim($code) !== '') {
            $applied = $this->redeemer->apply($code, $request['currency']);

            if (!$applied->ok()) {
                return self::refusal((string) $applied->error);
            }
        }

        $holds = $this->redeemer->holds();

        if ($holds === []) {
            return self::refusal(self::REQUIRED);
        }

        $environment = self::environment($order);
        $sessionHash = $this->redeemer->sessionHash();
        $orderId = (string) $order->getKey();
        $left = $request['minor'];
        $captures = [];
        $refusal = null;

        foreach ($holds as $hold) {
            if ($left <= 0) {
                // Not needed for this order: the card is free again.
                $this->balance->release($hold->uuid);
                continue;
            }

            // A test card never pays a live order, a live card never a test order.
            if ($hold->environment !== $environment || $hold->currency !== $request['currency']) {
                $this->balance->release($hold->uuid);
                $refusal ??= $hold->currency !== $request['currency'] ? GiftCardRedeemer::CURRENCY : GiftCardRedeemer::INVALID;
                continue;
            }

            $due = null;
            $onItsWay = false;

            try {
                $capture = DB::transaction(function () use ($order, $hold, $left, $sessionHash, $orderId, $request, $environment, &$due, &$onItsWay): ?Capture {
                    // The order row first, then the card's: concurrent payments of one order queue
                    // here and each debits at most what the order still owes after the others, and what
                    // none of them has reserved since the request. Asked here, as the customer may have
                    // submitted an earlier payment since, or a capture may not be in the shop's ledger yet.
                    $locked = $this->payable->lock($order);
                    $due = $locked === null ? 0 : min($left, $this->payable->cardMinor($locked, $request['currency']));
                    $onItsWay = $due <= 0 && $locked !== null && $this->payable->dueMinor($locked) > 0;

                    return $due <= 0 ? null : $this->balance->capture($hold->uuid, $due, $sessionHash, self::ORDER_SOURCE, $orderId, $request['kind'],
                        fn (Capture $capture) => $this->record($order, $capture, $environment));
                });
            } catch (\Throwable $e) {
                // This card's debit was rolled back and its hold stays for a retry; cards captured before stand.
                $this->logger->warning('aVoucher could not record a gift card payment of a sCommerce order.', ['order' => $orderId, 'exception' => $e::class]);
                $refusal = self::FAILED;
                break;
            }

            if ($due <= 0) {
                // Paid, or its money is on the way, meanwhile (another card, method or tab): nothing more is taken.
                $this->balance->release($hold->uuid);
                $left = 0;
                $refusal ??= $onItsWay ? OrderPay::IN_PROGRESS : self::NOTHING_DUE;
                continue;
            }

            if ($capture !== null) {
                $captures[] = $capture;
                $left = $due - $capture->amountMinor;
            }
        }

        // The session forgets cards that are captured or released; a card still held stays for a retry.
        $held = array_map(static fn (object $row) => (string) $row->uuid, $this->balance->activeHolds(array_map(static fn (Hold $hold) => $hold->uuid, $holds), $sessionHash));
        $this->redeemer->session()->forget(array_values(array_diff(array_map(static fn (Hold $hold) => $hold->uuid, $holds), $held)));

        if ($captures === []) {
            return self::refusal($refusal ?? GiftCardRedeemer::INVALID);
        }

        try {
            $outstanding = PayableOrders::collectible((new PaymentFlow())->summary($order));
        } catch (\Throwable) {
            $outstanding = max(0, $left);
        }

        $currency = $request['currency'];
        $out = [
            'success' => true,
            'giftcard' => [
                'redemptions' => array_map(static fn (Capture $c) => $c->uuid, $captures),
                'cards' => array_map(static fn (Capture $c) => CodeVault::mask($c->last4), $captures),
                'paid' => (new Money(array_sum(array_map(static fn (Capture $c) => $c->amountMinor, $captures)), $currency))->toDecimalString(),
                'outstanding' => (new Money($outstanding, $currency))->toDecimalString(),
                'currency' => $currency,
            ],
        ];

        if ($outstanding > 0 && $this->settings->restUrl !== '') {
            $out['redirectTo'] = str_replace('{order}', rawurlencode((string) $order->getAttribute('identifier')), $this->settings->restUrl);
        }

        return $out;
    }

    /**
     * The Finance capture, then one `captured` ledger row per card payment; runs inside the debit's
     * transaction, so a refusal of either rolls back the debit, the fact, its event and the row.
     */
    private function record(Model $order, Capture $capture, string $environment): void
    {
        $money = new Money($capture->amountMinor, $capture->currency);
        $treatment = self::treatment($capture);
        $fact = $this->payments->capture(new InternalCapture(...[
            'source' => self::NAME,
            'reference' => $capture->uuid,
            'money' => $money,
            'environment' => $environment,
            'ledgerKind' => $capture->kind,
            'commerceSource' => self::ORDER_SOURCE,
            'orderLocalId' => (string) $order->getKey(),
            'methodCode' => self::NAME,
            // An aFina before 0.1.85 has no such parameter.
            ...($treatment === null ? [] : ['treatment' => $treatment]),
        ]));

        (new PaymentFlow())->record($order, new LedgerEntry(
            $capture->kind,
            'captured',
            SCommerceLedger::amount($money),
            $capture->currency,
            self::provider($environment),
            $capture->uuid,
            null,
            ['environment' => $environment, 'card' => CodeVault::mask($capture->last4), 'issuer' => $capture->issuer, 'source' => 'avoucher',
                'afina_payment_id' => $fact->paymentId, 'afina_fact_id' => $fact->factId, 'method_code' => self::NAME]
                + ($capture->movementUuid === null ? [] : ['voucher_treatment' => $capture->treatment, 'liability_movement' => $capture->movementUuid]),
        ));
    }

    /**
     * The card's treatment as its redemption movement recorded it; a later classification never changes it.
     * Null without a movement, or with an aFina before 0.1.85.
     */
    private static function treatment(Capture $capture): ?CaptureTreatment
    {
        return $capture->treatment === null || $capture->movementUuid === null || !class_exists(CaptureTreatment::class) ? null
            : new CaptureTreatment(Treatment::role($capture->treatment, Movement::REDEMPTION), $capture->treatment, $capture->movementUuid);
    }

    /**
     * The request sCommerce computed (checkout with a schedule, pay links), or the same
     * computation when it passed none: the next installment or the unpaid rest.
     *
     * @return array{kind: string, minor: int, currency: string}|string an error code
     */
    private function request(Model $order, array $data): array|string
    {
        $currency = strtoupper((string) $order->getAttribute('currency'));
        $request = $data['payment_request'] ?? null;

        if ($this->payable->savedMethodOnly() && $this->payable->dueMinor($order) <= 0) {
            return self::NOTHING_DUE;
        }

        if ($request === null) {
            $installment = PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order));

            if ($installment === null || !PaymentSchedule::isDue($installment, $order)) {
                // sCommerce leaves pending payments out of what it asks for; the order still owes the money.
                return $installment === null && $this->payable->pendingInShop($order) && $this->payable->dueMinor($order) > 0 ? OrderPay::IN_PROGRESS : self::NOTHING_DUE;
            }

            $request = PaymentSchedule::paymentRequest($order, $installment);
        }

        if (!is_array($request) || !in_array($request['kind'] ?? null, self::KINDS, true)
            || strtoupper((string) ($request['currency'] ?? '')) !== $currency
            || (string) ($request['orderIdentifier'] ?? '') !== (string) $order->getAttribute('identifier')
            || !is_numeric($request['amount'] ?? null) || (float) $request['amount'] <= 0) {
            return self::REQUEST_INVALID;
        }

        return ['kind' => (string) $request['kind'], 'minor' => SCommerceLedger::money($request['amount'], $currency)->amount_minor, 'currency' => $currency];
    }

    /** By identifier only, never by a client-sent numeric id; deleted orders are not paid. */
    private function order(array $data): ?Model
    {
        $request = is_array($data['payment_request'] ?? null) ? $data['payment_request'] : [];

        foreach ([$request['orderIdentifier'] ?? null, $data['identifier'] ?? null, $data['order'] ?? null] as $identifier) {
            if (is_string($identifier) && trim($identifier) !== '') {
                return $this->open($this->orders()->where('identifier', trim($identifier))->first());
            }
        }

        return null;
    }

    private function orders(): \Illuminate\Database\Eloquent\Builder
    {
        return (new $this->orderModel())->newQuery();
    }

    private function open(?Model $order): ?Model
    {
        return $order !== null && $order->getAttribute('deleted_at') === null ? $order : null;
    }

    /**
     * The refusal while another payment of the order is pending. The cards are free for another order, as when the
     * payment is found under the order lock.
     */
    public function inProgress(): array
    {
        foreach ($this->redeemer->holds() as $hold) {
            $this->redeemer->remove($hold->uuid);
        }

        return self::refusal(OrderPay::IN_PROGRESS);
    }

    private static function refusal(string $code): array
    {
        $text = $code === OrderPay::IN_PROGRESS ? 'giftcard_payment_pending' : strtolower($code);

        return ['success' => false, 'message' => (string) __('aVoucher::global.' . $text), 'error_code' => $code];
    }
}
