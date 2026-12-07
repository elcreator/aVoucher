<?php

namespace Elcreator\aVoucher\Promo;

use Carbon\Carbon;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Hooks\CodeRejected;
use Elcreator\aVoucher\Redemption\AttemptLimiter;
use Elcreator\aVoucher\Redemption\CheckoutSession;
use Illuminate\Support\Facades\DB;

/**
 * Promo code entry at checkout, the single place a promo code is accepted. It shares the
 * brute-force gate with gift cards. A valid code reserves one use for the session; the order
 * hook turns it into a discount when the order is placed.
 *
 * Unknown, voided, disabled, out-of-window, used-up single-use and rate-limited codes get the
 * same answer and the lookup runs in every case. Only a proven code answers more precisely
 * (minimum subtotal, scope, currency, limits, stacking).
 */
final class PromoRedeemer
{
    public const INVALID = 'PROMO_INVALID';
    public const EXHAUSTED = 'PROMO_EXHAUSTED';
    public const CUSTOMER_LIMIT = 'PROMO_CUSTOMER_LIMIT';
    public const NOT_STACKABLE = 'PROMO_NOT_STACKABLE';
    public const TOO_MANY = 'PROMO_TOO_MANY';

    /** Container key of an optional `\Closure(): ?Basket` with the current cart (bound by the sCommerce bridge). */
    public const CART = 'aVoucher.promo_cart';

    /**
     * @param Keys|\Closure(): Keys $keys
     * @param \Closure(): int $userId the logged-in customer, 0 for a guest
     */
    public function __construct(
        private CodeRepository $codes,
        private PromoRepository $promos,
        private PromoUsage $usage,
        private DiscountCalculator $calculator,
        private AttemptLimiter $limiter,
        private CheckoutSession $session,
        private PromoSettings $settings,
        private Keys|\Closure $keys,
        private \Closure $userId,
    ) {
    }

    /**
     * Every refusal also fires `aVoucher.CodeRejected` (without the code).
     *
     * @param Basket|null $cart the current cart when known: the code is checked against it and a preview returned
     */
    public function apply(#[\SensitiveParameter] string $code, ?Basket $cart = null): PromoApplyResult
    {
        $reason = null;
        $result = $this->attempt($code, $cart, $reason);

        if (!$result->ok()) {
            CodeRejected::fire(CodeRejected::PROMO, $reason ?? CodeRejected::reason((string) $result->error), $this->session->ip());
        }

        return $result;
    }

    /** @param string|null $reason set to the finer reason of a `PROMO_INVALID` answer */
    private function attempt(#[\SensitiveParameter] string $code, ?Basket $cart, ?string &$reason): PromoApplyResult
    {
        $sessionId = $this->session->id();
        $ip = $this->session->ip();
        $allowed = $this->limiter->allowed($sessionId, $ip);
        $row = $this->codes->findActive($code, CodeType::PROMO);
        $promoCode = $row === null ? null : $this->promos->code((int) $row->id);
        $promotion = $promoCode === null ? null : $this->promos->find((int) $promoCode->promotion_id);

        if ($promotion !== null) {
            $this->usage->sweep((int) $promotion->id);
            $promoCode = $this->promos->code((int) $promoCode->code_id);
        }

        $refused = !$allowed || $promotion === null || !PromoRepository::running($promotion) || $sessionId === '';
        $active = $refused ? [] : $this->active();
        $own = null;

        foreach ($active as $held) {
            if ((int) $held->use->code_id === (int) $row->id) {
                $own = $held;
                break;
            }
        }

        // A used-up single-use code answers like an unknown one, before any more precise answer.
        $usedUp = $promoCode !== null && $promoCode->max_uses !== null && (int) $promoCode->used_count + (int) $promoCode->reserved_count >= (int) $promoCode->max_uses;

        // Applying the same code again changes nothing, so the discount never doubles. The session's
        // own reservation may be what uses the code up; an expired one counts only while a slot is free.
        if ($own !== null && ($own->use->status === PromoUsage::RESERVED || !$usedUp)) {
            return PromoApplyResult::applied($own, $cart === null ? null : $this->preview($cart, $active, $own));
        }

        if ($refused || $usedUp) {
            if ($allowed && $row === null) {
                $this->limiter->fail($sessionId, $ip);
            }

            $reason = match (true) {
                !$allowed => CodeRejected::RATE_LIMITED,
                $promotion === null => CodeRejected::UNKNOWN,
                $sessionId === '' => CodeRejected::NO_SESSION,
                default => CodeRejected::UNAVAILABLE,
            };

            return PromoApplyResult::refused(self::INVALID);
        }

        foreach ($active as $held) {
            if ((int) $held->promotion->id === (int) $promotion->id || !(bool) $held->promotion->stackable || !(bool) $promotion->stackable) {
                return PromoApplyResult::refused(self::NOT_STACKABLE);
            }
        }

        if (count($active) >= $this->settings->maxCodes) {
            return PromoApplyResult::refused(self::TOO_MANY);
        }

        $candidate = new AppliedPromo((object) ['code_id' => (int) $row->id, 'id' => PHP_INT_MAX], $promotion, $promoCode, PromoRepository::label($promoCode, (string) $row->code_last4));

        if ($cart !== null) {
            $preview = $this->preview($cart, [...$active, $candidate], $candidate);

            if (!$preview->ok()) {
                return PromoApplyResult::refused((string) $preview->refusal);
            }
        }

        try {
            $use = $this->usage->reserve($promotion, (int) $row->id, $this->customerKey(), $this->sessionHash(), $this->settings->holdMinutes);
        } catch (PromoRefused $e) {
            return PromoApplyResult::refused($e->errorCode);
        }

        $this->session->addPromo((string) $use->uuid);
        $applied = new AppliedPromo($use, $promotion, $promoCode, $candidate->label);

        return PromoApplyResult::applied($applied, $preview ?? null);
    }

    /** Takes a code off the checkout and releases its use; only a use of this session. */
    public function remove(string $uuid): bool
    {
        if (!in_array($uuid, $this->session->promos(), true)) {
            return false;
        }

        $this->session->forgetPromos([$uuid]);

        return $this->usage->release($uuid, PromoUsage::RELEASED, $this->sessionHash());
    }

    /** @return list<AppliedPromo> the session's reserved codes, oldest first; ended ones leave the session */
    public function active(): array
    {
        $ids = $this->session->promos();
        $hash = $this->sessionHash();
        $active = [];
        $gone = [];

        foreach ($ids as $uuid) {
            $use = $this->usage->find($uuid);

            if ($use !== null && $use->status === PromoUsage::RESERVED && Carbon::parse($use->expires_at)->isPast()) {
                $this->usage->release($uuid, PromoUsage::EXPIRED);
                $use = $this->usage->find($uuid);
            }

            $promoCode = $use === null ? null : $this->promos->code((int) $use->code_id);
            $promotion = $promoCode === null ? null : $this->promos->find((int) $promoCode->promotion_id);
            $code = $promoCode === null ? null : DB::table('avoucher_codes')->where('id', $use->code_id)->first();

            // An expired use stays in the session: the order hook takes it again if a slot is free.
            if ($use === null || $promotion === null || $code === null || ($hash !== null && $use->session_hash !== $hash)
                || !in_array($use->status, [PromoUsage::RESERVED, PromoUsage::EXPIRED], true)) {
                $gone[] = $uuid;
                continue;
            }

            $active[] = new AppliedPromo($use, $promotion, $promoCode, PromoRepository::label($promoCode, (string) $code->code_last4));
        }

        if ($gone !== []) {
            $this->session->forgetPromos($gone);
        }

        return $active;
    }

    /**
     * The discount of each code on a basket, applied in the order they were entered: each one
     * works on what the earlier ones left, so the total never exceeds the basket.
     *
     * @param list<AppliedPromo> $promos
     * @return list<array{promo: AppliedPromo, discount: Discount}>
     */
    public function price(Basket $basket, array $promos): array
    {
        $taken = [];
        $takenShipping = 0;
        $out = [];

        foreach ($promos as $promo) {
            $discount = $this->calculator->compute($promo->rule(), $basket, $taken, $takenShipping);

            if ($discount->ok()) {
                foreach ($discount->lines as $key => $minor) {
                    $taken[$key] = ($taken[$key] ?? 0) + $minor;
                }

                $takenShipping += $discount->shippingMinor;
            }

            $out[] = ['promo' => $promo, 'discount' => $discount];
        }

        return $out;
    }

    /**
     * Keyed hash of who uses a code, for the per-customer limit: the logged-in customer, else the
     * guest's email when known (at order time), else the session.
     */
    public function customerKey(?int $userId = null, ?string $email = null): string
    {
        $userId ??= (int) ($this->userId)();
        $email = $email === null ? '' : strtolower(trim($email));
        $identity = $userId > 0 ? 'user:' . $userId : ($email !== '' ? 'email:' . $email : 'session:' . $this->session->id());

        return hash_hmac('sha256', $identity, $this->keys()->customers());
    }

    /** Keyed hash of the session id that binds uses to it (the same as for gift card holds); null without a session. */
    public function sessionHash(): ?string
    {
        $id = $this->session->id();

        return $id === '' ? null : hash_hmac('sha256', $id, $this->keys()->sessions());
    }

    public function session(): CheckoutSession
    {
        return $this->session;
    }

    public function settings(): PromoSettings
    {
        return $this->settings;
    }

    /** @param list<AppliedPromo> $promos */
    private function preview(Basket $cart, array $promos, AppliedPromo $of): Discount
    {
        foreach ($this->price($cart, $promos) as $priced) {
            if ($priced['promo'] === $of) {
                return $priced['discount'];
            }
        }

        return Discount::refused(DiscountCalculator::NOT_APPLICABLE);
    }

    private function keys(): Keys
    {
        if ($this->keys instanceof \Closure) {
            $this->keys = ($this->keys)();
        }

        return $this->keys;
    }
}
