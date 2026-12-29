<?php

namespace Elcreator\aVoucher\Delivery;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\PackageMail;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aVoucher\Codes\CodeStatus;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\GiftCards\IssueFailure;
use Elcreator\aVoucher\Privacy\Recipient;
use Elcreator\aVoucher\Privacy\RecipientData;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Psr\Log\LoggerInterface;

/**
 * Emails the codes of an order: to the recipient a card names, else to the buyer's address read
 * from the order at send time (never stored). Sending is tracked apart from issuing: a card is
 * marked mailed only after the mail system took the message, so a failure is retried without
 * issuing anything, and a repeated event sends nothing. With the built-in mailer and an aFina that
 * has PackageMails, the e-mail goes through aFina and shows in its log; a mailer the site bound is
 * used as it is.
 */
final class GiftCardMailer
{
    public const VIEW = 'aVoucher::mail.giftcards';

    /**
     * @param \Closure(): array{name: string, url: string} $site
     * @param (\Closure(): ?\Elcreator\aFina\BuyerMail\PackageMails)|null $afina
     */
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
        private ?\Closure $afina = null,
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
            $groups[$to] ??= ['rows' => [], 'recipient' => $recipient?->email !== null ? $recipient : null, 'erasable' => false];
            // The buyer may be the recipient of another card, whichever comes first.
            $groups[$to]['erasable'] = $groups[$to]['erasable'] || $recipient?->email !== null;
            $groups[$to]['rows'][] = $row;
        }

        $sent = 0;
        $refused = false;

        foreach ($groups as $to => $group) {
            $ids = array_map(static fn (object $row) => (int) $row->id, $group['rows']);

            if ($to === '') {
                foreach ($ids as $id) {
                    $this->journal->record($id, 'mail_skipped', $actor, ['reason' => 'no_address']);
                }

                continue;
            }

            // One address that fails must not keep the others from their cards.
            if (!$this->send((string) $to, $order, $environment, $group['rows'], $group['recipient'], $action)) {
                $refused = true;
                $group['erasable'] && $this->forgetErased((string) $to);

                continue;
            }

            $this->cards->markMailed($ids);

            foreach ($ids as $id) {
                $this->journal->record($id, $action, $actor, ['to' => $group['recipient'] !== null ? 'recipient' : 'buyer']);
            }

            $group['erasable'] && $this->forgetErased((string) $to);
            $sent += count($ids);
        }

        if ($refused) {
            throw self::failed();
        }

        return $sent;
    }

    /**
     * @param list<object> $rows
     * @return bool false when aFina did not send it, or cannot tell; a failure of another mailer throws
     */
    private function send(string $to, OrderSnapshot $order, string $environment, array $rows, ?Recipient $recipient, string $action): bool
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

        $subject = (string) __('aVoucher::global.mail_subject', ['site' => $site['name']]);
        $afina = $this->mailer::class === EvoMailer::class && $this->afina !== null ? ($this->afina)() : null;

        if ($afina === null) {
            try {
                $this->mailer->send($to, $subject, $html);
            } catch (\RuntimeException $e) {
                throw self::failed($e);
            }

            return true;
        }

        try {
            $identity = new OrderIdentity($environment, $order->source, $order->localId);
        } catch (\InvalidArgumentException) {
            $identity = null;
        }

        $outcome = $afina->send(new PackageMail(
            package: 'aVoucher',
            kind: $action === 'resent' ? 'giftcards_resend' : 'giftcards',
            audience: $recipient !== null ? PackageMail::RECIPIENT : PackageMail::BUYER,
            environment: $environment,
            recipient: $to,
            subject: $subject,
            html: $html,
            order: $identity,
            reference: (string) $rows[0]->id, // the card row, never a code
        ));

        // An unclear answer is retried too: a second e-mail is better than a paid card that never arrives.
        return $outcome->status === BuyerMail::SENT;
    }

    /**
     * A recipient erased while the e-mail was going out: aFina recorded the address after the erasure had cleared it. An
     * erasure that ends later finds the record itself.
     */
    private function forgetErased(string $email): void
    {
        try {
            if ($this->afina !== null && $this->recipients->count($email) === 0) {
                ($this->afina)()?->forget($email);
            }
        } catch (\Throwable $e) {
            // The e-mail is sent: this must not have it sent again.
            $app = Container::getInstance();
            $app->bound(LoggerInterface::class) && $app->make(LoggerInterface::class)
                ->warning('aVoucher: the address of an erased recipient may be left in the e-mail log of aFina; repeat the erasure.', ['exception' => $e::class]);
        }
    }

    private static function failed(?\Throwable $previous = null): IssueFailure
    {
        return new IssueFailure(IssueFailure::MAIL_FAILED, 'The gift card email could not be sent; it is retried.', true, null, $previous);
    }
}
