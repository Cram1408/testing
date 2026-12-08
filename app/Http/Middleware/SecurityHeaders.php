<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * BUG-063: baseline security headers on every response.
 *
 * The CSP is enforcing but deliberately permissive where the current
 * front-end requires it: inline scripts/styles and the Tailwind Play CDN
 * (which compiles in-browser, hence 'unsafe-eval'), Google Fonts,
 * Font Awesome, Firebase Auth (gstatic + identity endpoints + popup),
 * reCAPTCHA, and Razorpay Checkout. Tightening script-src (nonces,
 * self-hosted Tailwind build instead of the CDN — which also removes
 * the un-SRI-able CDN script) is the follow-up; do not add new origins
 * here without checking what actually loads them.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "base-uri 'self'",
                "object-src 'none'",
                "frame-ancestors 'self'",
                "form-action 'self' https://checkout.razorpay.com https://api.razorpay.com",
                "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.tailwindcss.com https://www.gstatic.com https://www.google.com https://checkout.razorpay.com https://*.razorpay.com",
                "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com",
                "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com",
                "img-src 'self' data: blob: https:",
                "connect-src 'self' https://*.googleapis.com https://*.firebaseio.com https://*.razorpay.com https://www.google.com",
                "frame-src 'self' https://checkout.razorpay.com https://*.razorpay.com https://www.google.com https://*.firebaseapp.com https://accounts.google.com",
                "worker-src 'self' blob:",
                "manifest-src 'self'",
            ]),
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            // Firebase/Google sign-in uses a popup; allow it to talk back.
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
        ];

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // HSTS only over HTTPS, so local http development is unaffected.
        if ($request->secure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
