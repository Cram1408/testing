<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\CustomerAccountController;
use App\Http\Controllers\CustomerAuthController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\OtpController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [CustomerAuthController::class, 'showLogin'])->name('login');
Route::post('/login', [CustomerAuthController::class, 'login'])->middleware('throttle:customer-login');
Route::get('/register', [CustomerAuthController::class, 'showRegister'])->name('register');
Route::post('/register', [CustomerAuthController::class, 'register'])->middleware('throttle:customer-register'); // BUG-051
Route::post('/logout', [CustomerAuthController::class, 'logout'])->name('logout');

Route::get('/forgot-password', [ForgotPasswordController::class, 'showForgotForm'])->name('password.request');
Route::post('/forgot-password/otp-reset', [ForgotPasswordController::class, 'resetWithOtp'])->middleware('throttle:password-reset')->name('password.otp.reset');
Route::post('/forgot-password/email', [ForgotPasswordController::class, 'sendResetEmail'])->middleware('throttle:password-reset')->name('password.email');
Route::get('/reset-password/{token}', [ForgotPasswordController::class, 'showResetForm'])->name('password.reset');
Route::post('/reset-password', [ForgotPasswordController::class, 'resetWithEmail'])->middleware('throttle:password-reset')->name('password.update');

Route::get('/auth/google', [GoogleAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'handleGoogleCallback'])->middleware('throttle:firebase-login')->name('auth.google.callback');
Route::post('/auth/google/firebase', [GoogleAuthController::class, 'handleFirebaseLogin'])->middleware('throttle:firebase-login')->name('auth.google.firebase'); // BUG-013
Route::post('/otp/send', [OtpController::class, 'send'])->middleware('throttle:otp-send')->name('otp.send');
Route::post('/otp/verify', [OtpController::class, 'verify'])->middleware('throttle:otp-verify')->name('otp.verify');

Route::middleware(['auth', 'account.active'])->group(function () {
    Route::get('/account', [CustomerAccountController::class, 'dashboard'])->name('customer.dashboard');
    Route::get('/account/profile', [CustomerAccountController::class, 'profile'])->name('customer.profile');
    Route::put('/account/profile', [CustomerAccountController::class, 'updateProfile'])->name('customer.profile.update');
    Route::get('/account/orders', [CustomerAccountController::class, 'orders'])->name('customer.orders');
    Route::get('/account/orders/{orderNumber}', [CustomerAccountController::class, 'orderDetail'])->name('customer.orders.show');
    Route::get('/account/orders/{orderNumber}/invoice', [CustomerAccountController::class, 'invoice'])->name('customer.orders.invoice');
});

