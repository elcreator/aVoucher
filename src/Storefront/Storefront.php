<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aVoucher\Delivery\CardPresenter;
use Elcreator\aVoucher\Delivery\GuestLinks;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\Orders\OrderSource;

/**
 * Which codes a visitor may see. Never a bare order id from the request: only the order this
 * session just placed, the logged-in customer's own cards, or a valid signed guest link.
 */
final class Storefront
{
    public function __construct(
        private GiftCardRepository $cards,
        private CardPresenter $presenter,
        private GuestLinks $links,
        private GiftCardSettings $settings,
        private OrderSource $orders,
    ) {
    }

    /**
     * The order the session just placed (sCommerce keeps its id in `$_SESSION['orderNumber']`).
     * `pending` is true while that order has gift card lines but its payment has not issued them yet.
     *
     * @param array<string, mixed>|null $session defaults to $_SESSION
     * @return array{cards: list<array<string, mixed>>, pending: bool}
     */
    public function thankYou(?array $session = null): array
    {
        $session ??= $_SESSION ?? [];
        $orderId = $session['orderNumber'] ?? null;

        if (!is_int($orderId) && !(is_string($orderId) && ctype_digit($orderId))) {
            return ['cards' => [], 'pending' => false];
        }

        return $this->forOrder($this->settings->orderSource, (string) $orderId, null);
    }

    /** @return array{cards: list<array<string, mixed>>, pending: bool} the customer's own cards, newest last */
    public function account(string $customerId): array
    {
        $customerId = trim($customerId);

        return ['cards' => $customerId === '' || $customerId === '0' ? [] : $this->presenter->forBuyer($this->cards->forCustomer($customerId)), 'pending' => false];
    }

    /** @return array{cards: list<array<string, mixed>>, pending: bool}|null null for a foreign, altered or expired link */
    public function guest(#[\SensitiveParameter] string $token): ?array
    {
        $link = $this->links->verify($token);

        return $link === null ? null : $this->forOrder($link['source'], $link['order'], $link['environment']);
    }

    /** @return array{cards: list<array<string, mixed>>, pending: bool} */
    private function forOrder(string $source, string $orderId, ?string $environment): array
    {
        $cards = $this->presenter->forBuyer($this->cards->forOrder($source, $orderId, $environment));

        return ['cards' => $cards, 'pending' => $cards === [] && $this->expectsCards($source, $orderId)];
    }

    private function expectsCards(string $source, string $orderId): bool
    {
        if ($source !== $this->settings->orderSource || $this->settings->skus === [] || !$this->orders->available()) {
            return false;
        }

        try {
            $order = $this->orders->provider()->get($orderId);
        } catch (\Throwable) {
            return false;
        }

        foreach ($order->lines as $line) {
            if ($this->settings->isGiftCard($line)) {
                return true;
            }
        }

        return false;
    }
}
