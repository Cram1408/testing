<?php

namespace App\Support;

/**
 * Canonical Indian mobile number handling (BUG-051 / BUG-018 residual).
 *
 * Stored form is always the bare 10-digit number. Inputs such as
 * "+91 98765 43210", "919876543210" or "09876543210" normalise to
 * "9876543210" so semantic duplicates cannot bypass the unique index.
 */
class PhoneNumber
{
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return $digits;
    }

    public static function isValid(?string $phone): bool
    {
        $normalized = self::normalize($phone);

        return $normalized !== null && (bool) preg_match('/^[6-9]\d{9}$/', $normalized);
    }
}
