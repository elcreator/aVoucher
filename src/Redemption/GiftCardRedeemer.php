<?php

namespace Elcreator\aVoucher\Redemption;

use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Hooks\CodeRejected;
use Illuminate\Support\Facades\DB;

/**
 * Code entry at checkout, the single place a gift card code is accepted. A valid code holds the
 * card's available balance for the session; the payment method captures it later.
 *
 * Unknown, voided, expired and rate-limited entries get the same answer, and the lookup runs in
 * every case, so neither the answer nor its timing tells them apart.
 */
final class GiftCardRedeemer
{
    /** Unknown, voided or expired code, or too many failed entries: one answer for all. */
    public const INVALID = 'GIFTCARD_INVALID';
    public const CURRENCY = 'GIFTCARD_CURRENCY';
    public const NO_BALANCE = 'GIFTCARD_NO_BALANCE';
    public const TOO_MANY = 'GIFTCARD_TOO_MANY';

    /** Container key of an optional `\Closure(): ?string` with the cart currency (bound by the sCommerce bridge). */
    public const CART_CURRENCY = 'aVoucher.cart_currency';

    /** Container key of an optional `\Closure(): bool`: whether the sCommerce payment method row is active (bound by the bridge). */
    public const METHOD_ACTIVE = 'aVoucher.method_active';

    /** @param Keys|\Closure(): Keys $keys */
    public function __construct(
        private CodeRepository $codes,
        private GiftCardBalance $balance,
        private AttemptLimiter $limiter,
        private CheckoutSession $session,
        private RedeemSettings $settings,
        private Keys|\Closure $keys,
        private ?\Closure $methodActive = null,
    ) {
    }

    /** The one rule "the method is available": switched on in the configuration and, with sCommerce, its method row active. */
    public function enabled(): bool
    {
        return $this->settings->enabled && ($this->methodActive === null || (bool) ($this->methodActive)());
    }

    /**
     * Every refusal also fires `aVoucher.CodeRejected` (without the code).
     *
     * @param string|null $currency the cart currency when known; a card in another one is refused
     */
    public function apply(#[\SensitiveParameter] string $code, ?string $currency = null): ApplyResult
    {
        if (!$this->enabled()) {
            $this->releaseWhenDisabled();
            // Same answer as an unknown code; no lookup, so nothing about the code is revealed.
            CodeRejected::fire(CodeRejected::GIFT_CARD, CodeRejected::UNAVAILABLE, $this->session->ip());

            return ApplyResult::refused(self::INVALID);
        }

        $reason = null;
        $result = $this->attempt($code, $currency, $reason);

        if (!$result->ok()) {
            CodeRejected::fire(CodeRejected::GIFT_CARD, $reason ?? CodeRejected::reason((string) $result->error), $this->session->ip());
        }

        return $result;
    }

    /** @param string|null $reason set to the finer reason of a `GIFTCARD_INVALID` answer */
    private function attempt(#[\SensitiveParameter] string $code, ?string $currency, ?string &$reason): ApplyResult
    {
        $sessionId = $this->session->id();
        $ip = $this->session->ip();
        $allowed = $this->limiter->allowed($sessionId, $ip);
        $row = $this->codes->findActive($code, CodeType::GIFT_CARD);

        if (!$allowed || $row === null || $sessionId === '') {
            if ($allowed && $row === null) {
                $this->limiter->fail($sessionId, $ip);
            }

            $reason = !$allowed ? CodeRejected::RATE_LIMITED : ($row === null ? CodeRejected::UNKNOWN : CodeRejected::NO_SESSION);

            return ApplyResult::refused(self::INVALID);
        }

        $hash = $this->sessionHash();
        $holds = $this->balance->activeHolds($this->session->holds(), $hash);

        foreach ($holds as $held) {
            if ((int) $held->code_id === (int) $row->id) {
                return ApplyResult::applied(Hold::fromRow($held));
            }
        }

        $card = DB::table('avoucher_gift_cards')->where('code_id', $row->id)->first();

        if ($card === null) {
            $reason = CodeRejected::UNKNOWN;

            return ApplyResult::refused(self::INVALID);
        }

        if ($currency !== null && $currency !== '' && strtoupper($currency) !== $card->currency) {
            return ApplyResult::refused(self::CURRENCY);
        }

        if (count($holds) >= $this->settings->maxCards) {
            return ApplyResult::refused(self::TOO_MANY);
        }

        $hold = $this->balance->hold($row, $hash, $this->settings->holdMinutes);

        if ($hold === null) {
            return ApplyResult::refused(self::NO_BALANCE);
        }

        $this->session->add($hold->uuid);

        return ApplyResult::applied($hold);
    }

    /** Takes a card off the checkout and releases its hold; only a hold of this session. */
    public function remove(string $uuid): bool
    {
        if (!in_array($uuid, $this->session->holds(), true)) {
            return false;
        }

        $this->session->forget([$uuid]);

        return $this->balance->release($uuid, GiftCardBalance::RELEASED, $this->sessionHash());
    }

    /**
     * The one cleanup for the switched-off state: the widget is hidden, so the customer cannot
     * remove holds; free the balance now. Every disabled early return calls it.
     *
     * @return bool true when gift cards are off
     */
    public function releaseWhenDisabled(): bool
    {
        if ($this->enabled()) {
            return false;
        }

        $ids = $this->session->holds();

        foreach ($ids as $uuid) {
            $this->balance->release($uuid, GiftCardBalance::RELEASED, $this->sessionHash());
        }

        if ($ids !== []) {
            $this->session->forget($ids);
        }

        return true;
    }

    /** @return list<Hold> the session's active holds; ended ones leave the session */
    public function holds(): array
    {
        if ($this->releaseWhenDisabled()) {
            return [];
        }

        $ids = $this->session->holds();
        $rows = $ids === [] ? [] : $this->balance->activeHolds($ids, $this->sessionHash());
        $active = array_map(static fn (object $row) => (string) $row->uuid, $rows);

        if (count($active) !== count($ids)) {
            $this->session->forget(array_values(array_diff($ids, $active)));
        }

        return array_map(static fn (object $row) => Hold::fromRow($row), $rows);
    }

    /** Keyed hash of the session id that binds holds to it; null without a session. */
    public function sessionHash(): ?string
    {
        $id = $this->session->id();

        if ($id === '') {
            return null;
        }

        if ($this->keys instanceof \Closure) {
            $this->keys = ($this->keys)();
        }

        return hash_hmac('sha256', $id, $this->keys->sessions());
    }

    public function session(): CheckoutSession
    {
        return $this->session;
    }
}
