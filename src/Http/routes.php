<?php

use DevbigkellyBagisto\Stripe\Http\Controllers\StripeController;
use Illuminate\Support\Facades\Route;

Route::group([
    'middleware' => ['web', 'theme', 'locale', 'currency'],
], function () {
    Route::get('stripe-redirect', [StripeController::class, 'redirect'])->name('stripe.process');
    Route::get('stripe-success', [StripeController::class, 'success'])->name('stripe.success');
    Route::get('stripe-cancel', [StripeController::class, 'failure'])->name('stripe.cancel');
});

Route::post('stripe-webhook', [StripeController::class, 'webhook'])->name('stripe.webhook');