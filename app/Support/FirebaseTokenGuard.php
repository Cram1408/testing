<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Extra checks on an already signature-verified Firebase ID token
 * (BUG-057): the sign-in must be fresh, via the expected provider, and
 * the token is single-use (replay within its ~1h life is rejected; the
 * client can always fetch a fresh token from Firebase).
 */
class FirebaseTokenGuard
{
    /** Maximum age of the Firebase authentication, in seconds. */
    public const MAX_AUTH_AGE_SECONDS = 300;

    public static function passes(object $claims, string $expectedProvider, string $rawToken): bool
    {
        $authTime = $claims->get('auth_time');
        if (! is_numeric($authTime)
            || (int) $authTime < time() - self::MAX_AUTH_AGE_SECONDS
            || (int) $authTime > time() + 60) {
            return false;
        }

        $firebase = $claims->get('firebase');
        $provider = is_array($firebase)
            ? ($firebase['sign_in_provider'] ?? null)
            : ($firebase->sign_in_provider ?? null);
        if ($provider !== $expectedProvider) {
            return false;
        }

        // Single-use: atomically claim this exact token until it expires.
        $exp = $claims->get('exp');
        $ttl = is_numeric($exp) ? max(60, (int) $exp - time()) : 3600;

        return Cache::add('firebase_token_used_' . hash('sha256', $rawToken), true, $ttl);
    }
}
