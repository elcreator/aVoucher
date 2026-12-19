<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
use Elcreator\aVoucher\SCommerce\OrderPay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * aVoucher's pay links of a placed order: `POST avoucher/order/giftcard` (`order`, `giftcard_code`)
 * and `POST avoucher/order/pay` (`order`, `payment_method`). They answer like the sCommerce pay link:
 * JSON for scripts, else the result in `$_SESSION['payOrderResponse']` and a redirect, here straight
 * to the payment page when the method has one.
 */
final class OrderPayController
{
    /** sCommerce's one-time answer of a pay link. */
    public const RESPONSE = 'payOrderResponse';

    /** @param OrderPay|null $pay null without sCommerce or aFina Finance */
    public function __construct(private ?OrderPay $pay)
    {
    }

    public function giftCard(Request $request): Response
    {
        return $this->answer($request, $this->pay?->giftCard($request->input('order'), $request->input('giftcard_code')));
    }

    public function other(Request $request): Response
    {
        return $this->answer($request, $this->pay?->other($request->input('payment_method'), $request->all()));
    }

    /** @param array<string, mixed>|null $result */
    private function answer(Request $request, ?array $result): Response
    {
        $result ??= ['success' => false, 'message' => (string) __('aVoucher::global.giftcard_order_not_found'), 'error_code' => GiftCardCheckout::ORDER_NOT_FOUND, 'code' => 404];
        $success = ($result['success'] ?? false) === true;

        if ($request->expectsJson()) {
            $code = $result['code'] ?? null;
            $response = new JsonResponse($result, $success ? 200 : (is_int($code) && $code >= 400 && $code <= 599 ? $code : 422));
        } else {
            $_SESSION[self::RESPONSE] = $result;
            $page = $success && is_string($result['redirectTo'] ?? null) ? $result['redirectTo'] : '';
            $response = new RedirectResponse($page !== '' ? $page : GiftCardController::back($request), 303);
        }

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
