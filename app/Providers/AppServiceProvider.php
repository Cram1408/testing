<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // BUG-014: minimum 10 characters plus complexity everywhere
        // Password::defaults() is used. (No uncompromised/breach check:
        // it needs an outbound API call this app does not make.)
        Password::defaults(fn () => Password::min(10)->letters()->mixedCase()->numbers()->symbols());

        // BUG-013: named limiters (separate buckets per surface; the
        // numeric throttle:x,y form shares one per-IP counter across
        // routes, so limits would interfere with each other).
        RateLimiter::for('customer-login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() . '|' . strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        RateLimiter::for('admin-login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() . '|' . strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        RateLimiter::for('jwt-login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() . '|' . strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        RateLimiter::for('jwt-register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        RateLimiter::for('jwt-refresh', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('otp-send', fn (Request $request) => [
            Limit::perMinute(3)->by($request->ip() . '|' . (string) $request->input('phone')),
            Limit::perMinute(10)->by($request->ip()),
        ]);
        RateLimiter::for('otp-verify', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() . '|' . (string) $request->input('phone')),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        // BUG-013/051 residual: web registration and Firebase login were unthrottled.
        RateLimiter::for('customer-register', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() . '|' . strtolower((string) $request->input('email'))),
            Limit::perMinute(10)->by($request->ip()),
        ]);
        RateLimiter::for('firebase-login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('order-tracking', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('payment', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('order-view', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        // BUG-033: checkout/cart were unthrottled. Checkout is bounded
        // per IP+contact and per IP overall; cart mutations get a
        // generous per-IP cap that only stops scripting.
        RateLimiter::for('checkout', fn (Request $request) => [
            Limit::perMinutes(10, 5)->by($request->ip() . '|' . strtolower((string) $request->input('customer_email')) . '|' . (string) $request->input('customer_phone')),
            Limit::perHour(20)->by($request->ip()),
        ]);
        RateLimiter::for('cart', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
