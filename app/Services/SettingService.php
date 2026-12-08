<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SettingService
{
    protected static string $settingsFile = 'settings.json';

    /**
     * Default fallback settings for AchaarG.
     */
    public static function defaults(): array
    {
        return [
            // Store Identity & Legal
            'store_name'            => 'AchaarG',
            'store_tagline'         => 'Handcrafted Sun-Dried Pickles & Royal Mukhwas',
            'support_email'         => 'care@swaddesi.com',
            'support_phone'         => '+91 98765 43210',
            'store_address'         => 'Shop No. 12, Heritage Spice Market, Old Heritage Quarter, Jaipur, Rajasthan - 302001, India',
            'gstin_number'          => '08AABCA1234F1Z8',
            'fssai_number'          => '12224026000341',

            // Shipping & Delivery Policy
            'free_shipping_min'     => 499,
            'standard_shipping_fee' => 49,
            'delivery_estimate'     => '3 - 5 business days',
            'packaging_charge'      => 0,

            // Announcement & Top Bar
            'announcement_active'   => true,
            'announcement_badge'    => "Dadi's Secret",
            'announcement_text'     => "Sun-Dried Pickles in Kachi Ghani Mustard Oil & Royal Digestive Mukhwas",

            // Payment Gateways & Methods
            'enable_cod'            => true,
            'enable_online_upi'     => true,

            // Active Discount Coupons
            'coupons' => [
                [
                    'code'          => 'WELCOME10',
                    'discount_type' => 'percentage',
                    'value'         => 10,
                    'min_order'     => 299,
                    'is_active'     => true,
                    'description'   => '10% off for first-time orders',
                ],
                [
                    'code'          => 'DESI50',
                    'discount_type' => 'flat',
                    'value'         => 50,
                    'min_order'     => 599,
                    'is_active'     => true,
                    'description'   => 'Flat ₹50 off on orders above ₹599',
                ],
            ],
        ];
    }

    /**
     * Get a specific setting value with fallback.
     */
    public static function get(string $key, $fallback = null)
    {
        $all = self::all();
        if (array_key_exists($key, $all)) {
            return $all[$key];
        }

        $defaults = self::defaults();
        return $defaults[$key] ?? $fallback;
    }

    /**
     * Retrieve all settings merged with defaults.
     *
     * BUG-052: a corrupt settings file must not silently restore
     * default coupons or payment toggles. It fails closed instead:
     * no coupons, online/COD payment toggles off, and an error is
     * logged for the operator. Display-only defaults still apply so
     * the storefront renders.
     */
    public static function all(): array
    {
        $stored = self::readStored();
        if ($stored === null) {
            return array_merge(self::defaults(), [
                'coupons'           => [],
                'enable_cod'        => false,
                'enable_online_upi' => false,
            ]);
        }

        $merged = array_merge(self::defaults(), $stored);
        $merged['coupons'] = self::sanitizeCoupons($merged['coupons'] ?? []);

        return $merged;
    }

    /**
     * Save/update settings to storage.
     *
     * Refuses to overwrite a corrupt settings file (BUG-052) and
     * writes atomically under an exclusive lock.
     */
    public static function update(array $newSettings): void
    {
        if (self::readStored() === null) {
            throw new RuntimeException('Settings state is corrupt; refusing to overwrite it. Restore storage/app/' . self::$settingsFile . ' from backup.');
        }

        $current = self::all();
        $updated = array_merge($current, $newSettings);
        if (array_key_exists('coupons', $updated)) {
            $updated['coupons'] = self::sanitizeCoupons($updated['coupons']);
        }

        $dir = storage_path('app');
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $lock = fopen($dir . '/' . self::$settingsFile . '.lock', 'c');
        try {
            if ($lock) {
                flock($lock, LOCK_EX);
            }

            $tmp = $dir . '/' . self::$settingsFile . '.tmp-' . bin2hex(random_bytes(6));
            File::put($tmp, json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            rename($tmp, $dir . '/' . self::$settingsFile);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Stored settings, [] if the file does not exist yet, or null if
     * it exists but is corrupt (BUG-052).
     */
    protected static function readStored(): ?array
    {
        $path = storage_path('app/' . self::$settingsFile);
        if (! File::exists($path)) {
            return [];
        }

        $decoded = json_decode(File::get($path), true);
        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            Log::error('Corrupt settings file: ' . self::$settingsFile . '. Failing closed (no coupons, payment toggles off) until it is restored from backup.');

            return null;
        }

        return $decoded;
    }

    /**
     * Drop malformed, duplicate, or out-of-range coupons so invalid
     * stored state can never be redeemed (BUG-052/062).
     */
    protected static function sanitizeCoupons($coupons): array
    {
        if (! is_array($coupons)) {
            return [];
        }

        $clean = [];
        $seen = [];
        foreach ($coupons as $coupon) {
            if (! is_array($coupon)) {
                continue;
            }

            $code = strtoupper(trim((string) ($coupon['code'] ?? '')));
            $type = $coupon['discount_type'] ?? null;
            $value = $coupon['value'] ?? null;
            $minOrder = $coupon['min_order'] ?? 0;

            if ($code === '' || isset($seen[$code])
                || ! in_array($type, ['percentage', 'flat'], true)
                || ! is_numeric($value) || (float) $value <= 0
                || ($type === 'percentage' && (float) $value > 100)
                || ! is_numeric($minOrder) || (float) $minOrder < 0) {
                continue;
            }

            $seen[$code] = true;
            $clean[] = [
                'code'          => $code,
                'discount_type' => $type,
                'value'         => (float) $value,
                'min_order'     => (float) $minOrder,
                'is_active'     => ! empty($coupon['is_active']),
                'description'   => is_string($coupon['description'] ?? null) ? $coupon['description'] : '',
            ];
        }

        return $clean;
    }
}
