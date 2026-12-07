<?php

namespace Elcreator\aVoucher\Delivery;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\GiftCards\IssueFailure;
use Elcreator\aVoucher\Privacy\Recipient;
use Elcreator\aVoucher\Privacy\RecipientData;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * Emails the codes of an order: to the recipient a card names, else to the buyer's address read
 * from the order at send time (never stored). Sending is tracked apart from issuing: a card is
 * marked mailed only after the mail system took the message, so a failure is retried without
 * issuing anything, and a repeated event sends nothing.
 */
final class GiftCardMailer
{
    public const VIEW = 'aVoucher::mail.giftcards';

    /** @param \Closure(): array{name: string, url: string} $site */
    public function __construct(
        private MailerInterface $mailer,
        private GiftCardRepository $cards,
        private CardPresenter $presenter,
        private GuestLinks $links,
        private RecipientData $recipients,
        private ViewFactory $views,
        private Journal $journal,
        private GiftCardSettings $settings,
        private \Closure $site,
    ) {
    }

    /** @return int cards emailed now */
    public function sendPending(OrderSnapshot $order, string $environment): int
    {
        return $this->deliver($order, $environment, $this->cards->unmailed($order->source, $order->localId, $environment), 'mailed', Journal::SYSTEM);
    }

    /** A manager's resend of the active cards: the same codes again, nothing new is issued. */
    public function resend(OrderSnapshot $order, string $environment, string $actor): int
    {
        $rows = array_values(array_filter(
            $this->cards->forOrder($order->source, $order->localId, $environment),
            static fn (object $row) => $row->status === CodeStatus::ACTIVE,
        ));

        return $this->deliver($order, $environment, $rows, 'resent', $actor);
    }

    /** @param list<object> $rows */
    private function deliver(OrderSnapshot $order, string $environment, array $rows, string $action, string $actor): int
    {
        $buyer = Recipient::email(is_scalar($order->contact['email'] ?? null) ? (string) $order->contact['email'] : null);
        $groups = [];

        foreach ($rows as $row) {
            $recipient = $this->recipients->forCode((int) $row->id);
            $to = $recipient?->email ?? $buyer ?? '';
            $groups[$to] ??= ['rows' => [], 'recipient' => $recipient?->email !== null ? $recipient : null];
            $groups[$to]['rows'][] = $row;
        }

        $sent = 0;

        foreach ($groups as $to => $group) {
            $ids = array_map(static fn (object $row) => (int) $row->id, $group['rows']);

            if ($to === '') {
                foreach ($ids as $id) {
                    $this->journal->record($id, 'mail_skipped', $actor, ['reason' => 'no_address']);
                }

                continue;
            }

            $this->send((string) $to, $order, $environment, $group['rows'], $group['recipient']);
            $this->cards->markMailed($ids);

            foreach ($ids as $id) {
                $this->journal->record($id, $action, $actor, ['to' => $group['recipient'] !== null ? 'recipient' : 'buyer']);
            }

            $sent += count($ids);
        }

        return $sent;
    }

    /** @param list<object> $rows */
    private function send(string $to, OrderSnapshot $order, string $environment, array $rows, ?Recipient $recipient): void
    {
        $site = ($this->site)();
        $token = $this->links->token($order->source, $order->localId, $environment, $this->settings->guestLinkDays * 86400);
        $html = $this->views->make(self::VIEW, [
            'cards' => $this->presenter->forBuyer($rows),
            'recipient' => $recipient,
            'siteName' => $site['name'],
            'link' => $this->links->url($site['url'], $token),
            'linkDays' => $this->settings->guestLinkDays,
        ])->render();

        try {
            $this->mailer->send($to, (string) __('aVoucher::global.mail_subject', ['site' => $site['name']]), $html);
        } catch (\RuntimeException $e) {
            throw new IssueFailure(IssueFailure::MAIL_FAILED, 'The gift card email could not be sent; it is retried.', true, null, $e);
        }
    }
}
