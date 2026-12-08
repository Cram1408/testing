<?php

use App\Http\Controllers\Api\JwtAuthController;
use App\Http\Controllers\OtpController;
use App\Http\Controllers\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // BUG-032: API registration needs the same OTP proof as web; this
    // sends the code the register call must present.
    Route::post('/otp/send', [OtpController::class, 'send'])->middleware('throttle:otp-send')->name('api.auth.otp.send');
    Route::post('/register', [JwtAuthController::class, 'register'])->middleware('throttle:jwt-register')->name('api.auth.register');
    Route::post('/login', [JwtAuthController::class, 'login'])->middleware('throttle:jwt-login')->name('api.auth.login');
    Route::post('/refresh', [JwtAuthController::class, 'refresh'])->middleware('throttle:jwt-refresh')->name('api.auth.refresh');

    Route::middleware('jwt.auth')->group(function () {
        Route::get('/me', [JwtAuthController::class, 'me'])->name('api.auth.me');
        Route::post('/logout', [JwtAuthController::class, 'logout'])->name('api.auth.logout');
    });
});

// BUG-040: Razorpay server-to-server webhook (signature-verified,
// fails closed when RAZORPAY_WEBHOOK_SECRET is unset).
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])->name('webhooks.razorpay');
