<?php

// Excerpt from routes/api.php (inside the auth:sanctum group).

// Pay for gift cards with USDC on Stellar (Buildathon, Nov 2026).
Route::post('stellar/payment/{order}', [\App\Http\Controllers\Api\StellarPaymentController::class, 'start'])->middleware('throttle:wallet-money-movement')->name('api.stellar.payment.start');
Route::get('stellar/payment/{order}', [\App\Http\Controllers\Api\StellarPaymentController::class, 'status'])->middleware('throttle:60,1')->name('api.stellar.payment.status');
Route::get('stellar/settings', [\App\Http\Controllers\Api\StellarWalletController::class, 'settings'])->name('api.stellar.settings');
Route::get('wallet/stellar/check-address', [\App\Http\Controllers\Api\StellarWalletController::class, 'checkAddress'])->middleware('throttle:30,1')->name('api.wallet.stellar.check-address');
Route::post('wallet/stellar/cash-out', [\App\Http\Controllers\Api\StellarWalletController::class, 'cashOut'])->middleware('throttle:wallet-money-movement')->name('api.wallet.stellar.cash-out');
