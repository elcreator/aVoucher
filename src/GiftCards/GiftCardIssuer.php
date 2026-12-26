<?php

namespace Elcreator\aVoucher\GiftCards;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Privacy\Recipient;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\RecipientResolver;
use Elcreator\aVoucher\Support\SiteZone;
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
        private Treatments $treatments,
        private LiabilityLedger $liabilities,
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

        if ($refusal = $this->settings->refusal($line, $order->currency)) {
            throw new IssueFailure($refusal[0], $refusal[1], false, $key);
        }

        return (int) $line->quantity;
    }

    private function issueUnit(OrderSnapshot $order, OrderLine $line, int $unit, string $environment, string $eventId, ?Recipient $recipient): bool
    {
        $lineKey = self::lineKey($line);

        if ($this->cards->exists($environment, $order->source, $order->localId, $lineKey, $unit)) {
            return false;
        }

        try {
            DB::transaction(function () use ($order, $line, $lineKey, $unit, $environment, $eventId, $recipient): void {
                $this->treatments->lockRules(false);
                $now = Carbon::now();
                $code = $this->codes->create(
                    CodeType::GIFT_CARD,
                    $this->settings->issuer,
                    $environment,
                    $this->settings->validDays > 0 ? $now->copy()->setTimezone(SiteZone::name())->addDays($this->settings->validDays) : null,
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

                $this->treatments->stampIssued($code->id, $this->settings->issuer, [$line->sku, $line->productSku], $now);
                $this->liabilities->record($code->id, Movement::ISSUE, $line->unitPrice->amount_minor, 'issue:' . $code->uuid, 0,
                    ['order_source' => $order->source, 'order_local_id' => $order->localId], Journal::SYSTEM, $now);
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
