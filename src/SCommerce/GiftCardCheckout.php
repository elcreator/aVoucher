<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Redemption\Capture;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\Hold;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;

/**
 * What the gift card payment method does: pays an sCommerce order from the session's held cards.
 *
 * Each card's payment is one `captured` row of the sCommerce payments ledger, provider `giftcard`
 * (`giftcard-test` for test orders), providerRef the redemption id. No pending or authorized row
 * is ever written: holds live in aVoucher's own tables, so an abandoned checkout leaves nothing in
 * the ledger that would count as allocated money. The rest, if any, is paid by another method
 * through its pay link, which sCommerce asks only for the unpaid rest.
 */
final class GiftCardCheckout
{
    public const NAME = 'giftcard';
    public const ORDER_SOURCE = 'scommerce';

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
    ) {
    }

    /** Ledger namespace of an order environment. */
    public static function provider(string $environment): string
    {
        return $environment === CodeRepository::LIVE ? self::NAME : self::NAME . '-' . CodeRepository::TEST;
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
     * @return array{identifier: string, amount: string, currency: string}|null
     */
    public function button(int|string|array $data): ?array
    {
        $order = is_int($data) ? $this->open($this->orders()->whereKey($data)->first()) : $this->order(is_array($data) ? $data : ['identifier' => $data]);
        $request = $order === null ? null : $this->request($order, is_array($data) ? $data : []);

        return is_array($request)
            ? ['identifier' => (string) $order->getAttribute('identifier'), 'amount' => (new Money($request['minor'], $request['currency']))->toDecimalString(), 'currency' => $request['currency']]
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
            return self::refusal($request);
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

            try {
                $capture = $this->balance->capture($hold->uuid, $left, $sessionHash, self::ORDER_SOURCE, $orderId, $request['kind'],
                    fn (Capture $capture) => $this->record($order, $capture, $environment));
            } catch (\Throwable $e) {
                // This card's debit was rolled back and its hold stays for a retry; cards captured before stand.
                $this->logger->warning('aVoucher could not record a gift card payment of a sCommerce order.', ['order' => $orderId, 'exception' => $e::class]);
                $refusal = self::FAILED;
                break;
            }

            if ($capture !== null) {
                $captures[] = $capture;
                $left -= $capture->amountMinor;
            }
        }

        // The session forgets cards that are captured or released; a card still held stays for a retry.
        $held = array_map(static fn (object $row) => (string) $row->uuid, $this->balance->activeHolds(array_map(static fn (Hold $hold) => $hold->uuid, $holds), $sessionHash));
        $this->redeemer->session()->forget(array_values(array_diff(array_map(static fn (Hold $hold) => $hold->uuid, $holds), $held)));

        if ($captures === []) {
            return self::refusal($refusal ?? GiftCardRedeemer::INVALID);
        }

        try {
            $outstanding = (new PaymentFlow())->summary($order)->outstandingMinor();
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

    /** One `captured` ledger row per card payment; runs inside the debit's transaction. */
    private function record(Model $order, Capture $capture, string $environment): void
    {
        $money = new Money($capture->amountMinor, $capture->currency);

        (new PaymentFlow())->record($order, new LedgerEntry(
            $capture->kind,
            'captured',
            SCommerceLedger::amount($money),
            $capture->currency,
            self::provider($environment),
            $capture->uuid,
            null,
            ['environment' => $environment, 'card' => CodeVault::mask($capture->last4), 'issuer' => $capture->issuer, 'source' => 'avoucher'],
        ));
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

        if ($request === null) {
            $installment = PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order));

            if ($installment === null || !PaymentSchedule::isDue($installment, $order)) {
                return self::NOTHING_DUE;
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

    private static function refusal(string $code): array
    {
        return ['success' => false, 'message' => (string) __('aVoucher::global.' . strtolower($code)), 'error_code' => $code];
    }
}
