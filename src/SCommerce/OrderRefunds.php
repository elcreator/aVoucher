<?php

namespace Elcreator\aVoucher\SCommerce;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Elcreator\aVoucher\Redemption\Credit;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;

/**
 * Refunds of sCommerce orders paid by gift card: the money goes back onto the card, aFina Finance
 * gets the refund and a `refund` row (parent: the card's payment row) goes into the ledger, in one transaction.
 * A cancelled order is credited back automatically (`redeem.credit_on_cancel`).
 */
final class OrderRefunds
{
    public const CANCEL_ACTOR = 'scommerce-cancel';

    /** @param class-string<Model> $orderModel */
    public function __construct(
        private string $orderModel,
        private GiftCardRefunds $refunds,
        private RedeemSettings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int|null $amountMinor null: every gift card payment of the order in full
     * @return list<Credit>
     */
    public function refund(Model $order, ?int $amountMinor, string $reference, string $actor, string $reason = ''): array
    {
        return DB::transaction(function () use ($order, $amountMinor, $reference, $actor, $reason): array {
            // The order row first, as the debit takes it (GiftCardCheckout): a refund and a payment of
            // one order queue instead of deadlocking. Then the order's cards in ascending id, then each
            // redemption. A soft-deleted order is locked and credited too.
            (new $this->orderModel())->newQuery()->withoutGlobalScopes()->whereKey($order->getKey())->lockForUpdate()->first();

            return $this->credit($order, $amountMinor, $reference, $actor, $reason);
        });
    }

    /** @return list<Credit> */
    private function credit(Model $order, ?int $amountMinor, string $reference, string $actor, string $reason): array
    {
        $environment = GiftCardCheckout::environment($order);

        return $this->refunds->creditOrder(GiftCardCheckout::ORDER_SOURCE, (string) $order->getKey(), $amountMinor, $reference, $actor, $reason,
            static function (Credit $credit) use ($order, $environment): void {
                (new PaymentFlow())->record($order, new LedgerEntry(
                    'refund',
                    'refunded',
                    SCommerceLedger::amount(new Money($credit->amountMinor, $credit->currency)),
                    $credit->currency,
                    // The parent's provider: a payment from before 0.4.0 keeps its legacy key.
                    GiftCardCheckout::paymentProvider($credit->redemptionUuid, $environment),
                    $credit->uuid,
                    $credit->redemptionUuid,
                    ['environment' => $environment, 'source' => 'avoucher'] + ($credit->financeRefundId === null ? [] : [
                        'afina_payment_id' => $credit->financePaymentId, 'afina_fact_id' => $credit->financeFactId, 'afina_refund_id' => $credit->financeRefundId]),
                ));
            });
    }

    /** `sCommerce.OrderCancelled`: credits the order's gift card payments back. Never throws. */
    public function onCancelled(array $payload): void
    {
        if (!$this->settings->creditOnCancel || !isset($payload['orderId'])) {
            return;
        }

        try {
            $order = (new $this->orderModel())->newQuery()->whereKey($payload['orderId'])->first();

            if ($order !== null) {
                $this->refund($order, null, 'cancel:' . $order->getKey(), self::CANCEL_ACTOR, 'order cancelled');
            }
        } catch (\Throwable $e) {
            $this->logger->warning('aVoucher could not credit the gift card payments of a cancelled order back.', [
                'order' => (string) $payload['orderId'], 'exception' => $e::class]);
        }
    }
}
