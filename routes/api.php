<?php

use App\Http\Controllers\Api\JwtAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', [JwtAuthController::class, 'register'])->middleware('throttle:jwt-register')->name('api.auth.register');
    Route::post('/login', [JwtAuthController::class, 'login'])->middleware('throttle:jwt-login')->name('api.auth.login');
    Route::post('/refresh', [JwtAuthController::class, 'refresh'])->middleware('throttle:jwt-refresh')->name('api.auth.refresh');

    Route::middleware('jwt.auth')->group(function () {
        Route::get('/me', [JwtAuthController::class, 'me'])->name('api.auth.me');
        Route::post('/logout', [JwtAuthController::class, 'logout'])->name('api.auth.logout');
    });
});
