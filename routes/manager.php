<?php

use Elcreator\aVoucher\Manager\VoucherController;
use Illuminate\Support\Facades\Route;

/**
 * The forms of the gift card tab in aFina's module, included by `registerRoutingModule()` inside a group with the
 * `modules/{md5('aVoucher')}` prefix, the `mgr` middleware (manager session, CSRF) and the module ACL.
 */
Route::post('/cards/release', [VoucherController::class, 'release'])->name('aVoucher.manager.release');
Route::post('/treatments/approve', [VoucherController::class, 'approve'])->name('aVoucher.manager.treatment_approve');
Route::post('/proposals/approve', [VoucherController::class, 'approveProposal'])->name('aVoucher.manager.proposal_approve');
Route::post('/proposals/decline', [VoucherController::class, 'declineProposal'])->name('aVoucher.manager.proposal_decline');
