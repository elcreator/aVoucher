<?php

use Elcreator\aVoucher\Storefront\GuestLinkController;
use Illuminate\Support\Facades\Route;

// The guest link from the gift card email: authenticated by its signature, not a session.
Route::get('avoucher/codes/{token}', static fn (string $token) => app(GuestLinkController::class)($token))
    ->where('token', '[A-Za-z0-9_-]{1,400}\.[A-Za-z0-9_-]{43}')
    ->name('aVoucher.guest');
