<?php

use Elcreator\aVoucher\Storefront\GiftCardController;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Illuminate\Support\Facades\Route;

// The guest link from the gift card email: authenticated by its signature, not a session.
Route::get('avoucher/codes/{token}', static fn (string $token) => app(GuestLinkController::class)($token))
    ->where('token', '[A-Za-z0-9_-]{1,400}\.[A-Za-z0-9_-]{43}')
    ->name('aVoucher.guest');

// The gift card field of the cart or checkout; session and CSRF through the site's web middleware, as sCommerce's own routes.
Route::middleware('web')->group(static function (): void {
    Route::post('avoucher/giftcard', static fn () => app(GiftCardController::class)->apply(request()))->name('aVoucher.giftcard.apply');
    Route::post('avoucher/giftcard/remove', static fn () => app(GiftCardController::class)->remove(request()))->name('aVoucher.giftcard.remove');
});
