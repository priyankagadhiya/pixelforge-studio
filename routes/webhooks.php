<?php

use App\Http\Controllers\Webhooks\PixelforgeWebhookController;
use App\Http\Middleware\VerifyPixelforgeSignature;
use Illuminate\Support\Facades\Route;

// Loaded outside the web group: no session, cookies or CSRF.
Route::post('webhooks/pixelforge', PixelforgeWebhookController::class)
    ->middleware(['throttle:pixelforge-webhooks', VerifyPixelforgeSignature::class])
    ->name('webhooks.pixelforge');
