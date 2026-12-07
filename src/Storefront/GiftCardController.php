<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aFina\Events\Money;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\Hold;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gift card field of the cart or checkout: `POST avoucher/giftcard` enters a code,
 * `POST avoucher/giftcard/remove` takes a card off. JSON for scripts (`Accept: application/json`),
 * else a redirect back with a one-time message. All refusals of an unknown, voided, expired or
 * rate-limited code have the same status and body.
 */
final class GiftCardController
{
    /** @param \Closure(): ?string|null $currency the cart currency */
    public function __construct(private GiftCardRedeemer $redeemer, private ?\Closure $currency = null)
    {
    }

    public function apply(Request $request): Response
    {
        $code = $request->input('giftcard_code');
        $result = $this->redeemer->apply(is_string($code) ? $code : '', $this->currency === null ? null : ($this->currency)());

        return $this->answer($request, $result->ok(), (string) __($result->messageKey()), $result->error);
    }

    public function remove(Request $request): Response
    {
        $hold = $request->input('hold');
        $removed = is_string($hold) && $this->redeemer->remove($hold);

        return $this->answer($request, $removed, (string) __('aVoucher::global.' . ($removed ? 'giftcard_removed' : 'giftcard_not_applied')), $removed ? null : 'GIFTCARD_NOT_APPLIED');
    }

    /** @return list<array{id: string, card: string, held: string, currency: string, expires_at: string}> */
    public static function present(array $holds): array
    {
        return array_map(static fn (Hold $hold) => [
            'id' => $hold->uuid,
            'card' => CodeVault::mask($hold->last4),
            'held' => (new Money($hold->heldMinor, $hold->currency))->toDecimalString(),
            'currency' => $hold->currency,
            'expires_at' => $hold->expiresAt,
        ], $holds);
    }

    private function answer(Request $request, bool $success, string $message, ?string $error): Response
    {
        $body = ['success' => $success, 'message' => $message] + ($error === null ? [] : ['error_code' => $error])
            + ['cards' => self::present($this->redeemer->holds())];

        if ($request->expectsJson()) {
            $response = new JsonResponse($body, $success ? 200 : 422);
        } else {
            $this->redeemer->session()->flash(['success' => $success, 'message' => $message]);
            $response = new RedirectResponse(self::back($request), 303);
        }

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** The referring page of this site, else the site root: never an outside address. */
    private static function back(Request $request): string
    {
        $referer = (string) $request->headers->get('referer', '');
        $host = parse_url($referer, PHP_URL_HOST);

        return $referer !== '' && is_string($host) && strcasecmp($host, $request->getHost()) === 0 ? $referer : $request->getSchemeAndHttpHost() . '/';
    }
}
