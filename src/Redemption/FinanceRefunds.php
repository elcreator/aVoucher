<?php

namespace Elcreator\aVoucher\Redemption;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * Tells aFina Finance that money of a card payment went back onto the card: one refund of the payment's
 * capture per credit, in the credit's transaction. The refund's reference is the credit id, which is also the
 * reference of the shop's refund row, so aFina's ledger consumer finds that row instead of adding one.
 */
final class FinanceRefunds
{
    /** The person's own words stay in aVoucher's credit: every consumer of Finance would get them. */
    public const REASON = 'gift_card_credit';

    public function __construct(private InternalPayments $payments, private PaymentQueries $queries)
    {
    }

    /** Null without aFina Finance, or with an aFina that records no refunds of internal payments yet. */
    public static function find(Container $app): ?self
    {
        return $app->bound(InternalPayments::class) && method_exists(InternalPayments::class, 'refund')
            ? new self($app->make(InternalPayments::class), $app->make(PaymentQueries::class)) : null;
    }

    /**
     * The credit with the ids Finance gave its refund, or as it was when Finance does not know the payment: one
     * from before 0.4.0, or a capture taken without a Finance capture. A refusal is thrown and undoes the credit.
     *
     * @param object $redemption the captured `avoucher_redemptions` row
     */
    public function record(object $redemption, Credit $credit, string $actor): Credit
    {
        if (!$this->knows($redemption)) {
            return $credit;
        }

        // aFina limits bytes, aVoucher's column characters.
        $actor = mb_strcut($actor, 0, 64, 'UTF-8');
        $refund = $this->payments->refund(new InternalRefund(
            source: aVoucherServiceProvider::PAYMENT_SOURCE,
            reference: $credit->uuid,
            captureReference: $credit->redemptionUuid,
            money: new Money($credit->amountMinor, $credit->currency),
            reason: self::REASON,
            actorId: $actor === '' ? null : $actor,
        ));

        return $credit->recorded($refund->paymentId, $refund->factId, $refund->refundId);
    }

    private function knows(object $redemption): bool
    {
        for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
            $page = $this->queries->forOrder((string) $redemption->order_local_id, (string) $redemption->environment, (string) $redemption->order_source,
                limit: PaymentQueries::MAX_LIMIT, offset: $offset);

            foreach ($page as $payment) {
                if ($payment->provider === aVoucherServiceProvider::PAYMENT_SOURCE && $payment->remotePaymentId === (string) $redemption->uuid) {
                    return true;
                }
            }

            if (count($page) < PaymentQueries::MAX_LIMIT) {
                return false;
            }
        }
    }
}
