<?php

namespace Elcreator\aVoucher\Manager;

use Elcreator\aVoucher\Delivery\CardPresenter;
use Elcreator\aVoucher\Delivery\GiftCardMailer;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\Orders\OrderSource;

/**
 * What a manager may do with the cards of an order: list them (last 4 characters only) and
 * resend the email with the same codes. A screen or command calls these after its own
 * permission check.
 */
final class ManagerActions
{
    /** @param \Closure(): GiftCardMailer $mailer */
    public function __construct(
        private GiftCardRepository $cards,
        private CardPresenter $presenter,
        private OrderSource $orders,
        private \Closure $mailer,
    ) {
    }

    /** @return list<array<string, mixed>> no clear code in any field */
    public function list(string $source, string $localId): array
    {
        return $this->presenter->forManager($this->cards->forOrder($source, $localId));
    }

    /** @return int cards emailed */
    public function resend(string $source, string $localId, string $actor): int
    {
        $environments = array_values(array_unique(array_map(static fn (object $row) => (string) $row->environment, $this->cards->forOrder($source, $localId))));

        if ($environments === []) {
            return 0;
        }

        $order = $this->orders->provider()->get($localId);
        $sent = 0;

        foreach ($environments as $environment) {
            $sent += ($this->mailer)()->resend($order, $environment, $actor);
        }

        return $sent;
    }
}
