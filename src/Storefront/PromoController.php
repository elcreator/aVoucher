<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Promo\AppliedPromo;
use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The promo code field of the cart or checkout: `POST avoucher/promo` enters a code,
 * `POST avoucher/promo/remove` takes one off. JSON for scripts (`Accept: application/json`),
 * else a redirect back with a one-time message. Every refusal of an unknown, disabled, expired
 * or rate-limited code has the same status and body.
 */
final class PromoController
{
    public const FLASH = 'promo_flash';

    /** @param \Closure(): ?Basket|null $cart the current cart */
    public function __construct(private PromoRedeemer $redeemer, private ?\Closure $cart = null)
    {
    }

    public function apply(Request $request): Response
    {
        $code = $request->input('promo_code');
        $result = $this->redeemer->apply(is_string($code) ? $code : '', $this->cart());

        return $this->answer($request, $result->ok(), (string) __($result->messageKey()), $result->error);
    }

    public function remove(Request $request): Response
    {
        $use = $request->input('promo');
        $removed = is_string($use) && $this->redeemer->remove($use);

        return $this->answer($request, $removed, (string) __('aVoucher::global.' . ($removed ? 'promo_removed' : 'promo_not_applied')), $removed ? null : 'PROMO_NOT_APPLIED');
    }

    /**
     * The session's codes with their discount on the cart when it is known. A chosen public code
     * is shown as typed, a generated one by its last 4 characters.
     *
     * @return list<array{id: string, code: string, offer: string, discount: string|null, currency: string|null}>
     */
    public static function present(PromoRedeemer $redeemer, ?Basket $cart): array
    {
        $active = $redeemer->active();
        $priced = $cart === null ? [] : $redeemer->price($cart, $active);

        return array_map(static function (AppliedPromo $promo, int $index) use ($priced, $cart): array {
            $discount = $priced[$index]['discount'] ?? null;

            return [
                'id' => (string) $promo->use->uuid,
                'code' => $promo->label,
                'offer' => $promo->rule()->offer(),
                'discount' => $discount !== null && $discount->ok() ? (new Money($discount->totalMinor(), $cart->currency))->toDecimalString() : null,
                'currency' => $cart?->currency,
            ];
        }, $active, array_keys($active));
    }

    private function cart(): ?Basket
    {
        try {
            return $this->cart === null ? null : ($this->cart)();
        } catch (\Throwable) {
            return null; // the order hook checks the code against the order anyway
        }
    }

    private function answer(Request $request, bool $success, string $message, ?string $error): Response
    {
        $body = ['success' => $success, 'message' => $message] + ($error === null ? [] : ['error_code' => $error])
            + ['promos' => self::present($this->redeemer, $this->cart())];

        if ($request->expectsJson()) {
            $response = new JsonResponse($body, $success ? 200 : 422);
        } else {
            $this->redeemer->session()->flash(['success' => $success, 'message' => $message], self::FLASH);
            $response = new RedirectResponse(GiftCardController::back($request), 303);
        }

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
