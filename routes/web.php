<?php

use Elcreator\aVoucher\Storefront\GiftCardController;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\OrderPayController;
use Elcreator\aVoucher\Storefront\PromoController;
use Illuminate\Support\Facades\Route;

// The guest link from the gift card email: authenticated by its signature, not a session.
Route::get('avoucher/codes/{token}', static fn (#[\SensitiveParameter] string $token) => app(GuestLinkController::class)($token))
    ->where('token', '[A-Za-z0-9_-]{1,400}\.[A-Za-z0-9_-]{43}')
    ->name('aVoucher.guest');

// The gift card and promo code fields of the cart or checkout; session and CSRF through the site's web middleware, as sCommerce's own routes.
Route::middleware('web')->group(static function (): void {
    Route::post('avoucher/giftcard', static fn () => app(GiftCardController::class)->apply(request()))->name('aVoucher.giftcard.apply');
    Route::post('avoucher/giftcard/remove', static fn () => app(GiftCardController::class)->remove(request()))->name('aVoucher.giftcard.remove');
    Route::post('avoucher/promo', static fn () => app(PromoController::class)->apply(request()))->name('aVoucher.promo.apply');
    Route::post('avoucher/promo/remove', static fn () => app(PromoController::class)->remove(request()))->name('aVoucher.promo.remove');
});

// aVoucher's pay links of a placed order, with the CSRF check of sCommerce's own pay link where it has one (after 1.4.2).
$csrf = 'Seiger\\sCommerce\\Http\\Middleware\\VerifyStorefrontCsrfToken';
Route::middleware(class_exists($csrf) ? ['web', $csrf] : ['web'])->group(static function (): void {
    Route::post('avoucher/order/giftcard', static fn () => app(OrderPayController::class)->giftCard(request()))->name('aVoucher.giftcard.pay');
    Route::post('avoucher/order/pay', static fn () => app(OrderPayController::class)->other(request()))->name('aVoucher.order.pay');
});
