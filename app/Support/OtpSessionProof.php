<?php

namespace App\Support;

use Illuminate\Contracts\Session\Session;

/**
 * Timestamped, expiring, single-use OTP proof stored in the session
 * (BUG-057). Previously a bare boolean flag lived for the whole session,
 * so a phone verified hours earlier could still be used to register or
 * reset a password.
 */
class OtpSessionProof
{
    /** Minutes a verified-OTP proof stays usable. */
    public const TTL_MINUTES = 10;

    public static function key(string $purpose, string $phone): string
    {
        return "otp_verified_{$purpose}_{$phone}";
    }

    public static function grant(Session $session, string $purpose, string $phone): void
    {
        $session->put(self::key($purpose, $phone), now()->timestamp);
    }

    /**
     * Consume the proof: returns true only for a fresh timestamped proof,
     * and always removes it so it cannot be replayed. Legacy boolean
     * flags are rejected.
     */
    public static function consume(Session $session, string $purpose, string $phone): bool
    {
        $key = self::key($purpose, $phone);
        $value = $session->get($key);
        $session->forget($key);

        if (! is_int($value)) {
            return false;
        }

        return $value >= now()->subMinutes(self::TTL_MINUTES)->timestamp
            && $value <= now()->timestamp;
    }
}
