<?php

namespace Elcreator\aVoucher\Redemption;

use Illuminate\Support\Facades\DB;

/**
 * Extension point for refunds of orders paid by gift card: the money goes back onto the card,
 * never out as cash. The sCommerce cancel listener, a manager action or the site's own code calls
 * this. Idempotent by reference; aFina Finance gets one refund per credit (FinanceRefunds).
 *
 * A credit locks the redemption, then the card, then aFina's money of the order. A payment takes
 * the order's money before the card. So every caller locks the order row first, in a transaction
 * around the call (as `SCommerce\OrderRefunds` does): the two then queue there and never deadlock.
 * An order credit first locks all the order's cards in ascending id: two orders paid with the
 * same cards in a different sequence would otherwise lock them in opposite order.
 */
final class GiftCardRefunds
{
    public function __construct(private GiftCardBalance $balance)
    {
    }

    /**
     * Credits up to `amountMinor` of one redemption back (null: all of it still unrefunded).
     *
     * @param \Closure(Credit): void|null $ledger writes the shop's refund row in the same transaction
     */
    public function creditBack(string $redemptionUuid, ?int $amountMinor, string $reference, string $actor, string $reason = '', ?\Closure $ledger = null): ?Credit
    {
        return $this->balance->credit($redemptionUuid, $amountMinor, $reference, $actor, $reason, $ledger);
    }

    /**
     * Credits back every gift card payment of an order, in full (`amountMinor` null) or up to an
     * amount spread over the cards newest payment first. The reference is per redemption.
     *
     * @param \Closure(Credit): void|null $ledger
     * @return list<Credit>
     */
    public function creditOrder(string $orderSource, string $orderLocalId, ?int $amountMinor, string $reference, string $actor, string $reason = '', ?\Closure $ledger = null): array
    {
        return DB::transaction(function () use ($orderSource, $orderLocalId, $amountMinor, $reference, $actor, $reason, $ledger): array {
            $rows = $this->balance->capturedForOrder($orderSource, $orderLocalId);
            $this->balance->lockCards(array_map(static fn (object $row) => (int) $row->code_id, $rows));
            $credits = [];
            $left = $amountMinor;

            foreach (array_reverse($rows) as $row) {
                if ($left !== null && $left <= 0) {
                    break;
                }

                $credit = $this->balance->credit((string) $row->uuid, $left, $reference . '#' . $row->uuid, $actor, $reason, $ledger);

                if ($credit !== null) {
                    $credits[] = $credit;
                    $left = $left === null ? null : $left - $credit->amountMinor;
                }
            }

            return $credits;
        });
    }
}
