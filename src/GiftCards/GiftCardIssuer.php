<?php

namespace Elcreator\aVoucher\GiftCards;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Privacy\Recipient;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\RecipientResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Issues one gift card per unit of every gift card line of a paid order, exactly once: a unit
 * is keyed by environment, order, line and unit number, so a repeated event finds it instead.
 * Lines are judged one by one: a refused line issues nothing, the others still issue.
 */
final class GiftCardIssuer
{
    public function __construct(
        private CodeRepository $codes,
        private GiftCardRepository $cards,
        private GiftCardSettings $settings,
        private RecipientResolver $recipients,
        private RecipientData $recipientData,
    ) {
    }

    public function issue(OrderSnapshot $order, string $environment, string $eventId): IssueReport
    {
        $units = [];
        $refusals = [];

        foreach ($order->lines as $line) {
            if (!$this->settings->isGiftCard($line)) {
                continue;
            }

            try {
                $quantity = $this->check($order, $line);
            } catch (IssueFailure $e) {
                $refusals[] = $e;
                continue;
            }

            for ($unit = 1; $unit <= $quantity; $unit++) {
                $units[] = [$line, $unit];
            }
        }

        if ($units === []) {
            return new IssueReport(0, 0, $refusals);
        }

        $this->codes->warmUp();
        $recipient = $this->recipients->fromOrder($order);
        $issued = 0;

        foreach ($units as [$line, $unit]) {
            $issued += $this->issueUnit($order, $line, $unit, $environment, $eventId, $recipient) ? 1 : 0;
        }

        return new IssueReport($issued, count($units) - $issued, $refusals);
    }

    /** @return int whole units to issue */
    private function check(OrderSnapshot $order, OrderLine $line): int
    {
        $key = self::lineKey($line);

        // Under SKU recognition a product is known when the line names a catalogue product.
        if ($line->productId <= 0) {
            throw new IssueFailure(IssueFailure::UNKNOWN_PRODUCT, 'The gift card line names no catalogue product.', false, $key);
        }

        if ($this->settings->requireVirtual && $line->requiresShipping) {
            throw new IssueFailure(IssueFailure::NOT_VIRTUAL, 'The gift card product requires shipping; make it a Virtual product.', false, $key);
        }

        if ($line->unitPrice->currency !== $order->currency) {
            throw new IssueFailure(IssueFailure::CURRENCY_MISMATCH, "The line is priced in {$line->unitPrice->currency}, the order in {$order->currency}.", false, $key);
        }

        if ($line->unitPrice->amount_minor <= 0) {
            throw new IssueFailure(IssueFailure::ZERO_AMOUNT, 'The gift card line has no positive unit price.', false, $key);
        }

        if (!preg_match('/^\d{1,9}(\.0+)?$/', $line->quantity) || (int) $line->quantity < 1) {
            throw new IssueFailure(IssueFailure::INVALID_QUANTITY, 'A gift card quantity is a whole number of at least 1.', false, $key);
        }

        $quantity = (int) $line->quantity;

        if ($quantity > $this->settings->maxPerLine) {
            throw new IssueFailure(IssueFailure::QUANTITY_LIMIT, "The line asks for {$quantity} cards; at most {$this->settings->maxPerLine} are issued per line.", false, $key);
        }

        return $quantity;
    }

    private function issueUnit(OrderSnapshot $order, OrderLine $line, int $unit, string $environment, string $eventId, ?Recipient $recipient): bool
    {
        $lineKey = self::lineKey($line);

        if ($this->cards->exists($environment, $order->source, $order->localId, $lineKey, $unit)) {
            return false;
        }

        try {
            DB::transaction(function () use ($order, $line, $lineKey, $unit, $environment, $eventId, $recipient): void {
                $now = Carbon::now();
                $code = $this->codes->create(
                    CodeType::GIFT_CARD,
                    $this->settings->issuer,
                    $environment,
                    $this->settings->validDays > 0 ? $now->copy()->addDays($this->settings->validDays) : null,
                    ['order_source' => $order->source, 'order_local_id' => $order->localId, 'line_key' => $lineKey, 'unit' => $unit,
                        'amount_minor' => $line->unitPrice->amount_minor, 'currency' => $line->unitPrice->currency],
                );

                DB::table('avoucher_gift_cards')->insert([
                    'code_id' => $code->id,
                    'environment' => $environment,
                    'amount_minor' => $line->unitPrice->amount_minor,
                    'currency' => $line->unitPrice->currency,
                    'balance_minor' => $line->unitPrice->amount_minor,
                    'order_source' => $order->source,
                    'order_local_id' => $order->localId,
                    'line_key' => $lineKey,
                    'unit_index' => $unit,
                    'customer_id' => $order->customerId,
                    'event_id' => $eventId,
                    'mailed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($recipient !== null) {
                    $this->recipientData->store($code->id, $recipient);
                }
            });
        } catch (QueryException $e) {
            // A concurrent delivery issued the same unit first; its card stands.
            if ($this->cards->exists($environment, $order->source, $order->localId, $lineKey, $unit)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /** Fits the column; longer keys are hashed (stable, so the unit key stays the same). */
    private static function lineKey(OrderLine $line): string
    {
        return strlen($line->lineKey) <= 191 ? $line->lineKey : 'sha256:' . hash('sha256', $line->lineKey);
    }
}
