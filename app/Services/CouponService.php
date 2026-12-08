<?php

namespace App\Services;

/**
 * BUG-015: coupons are defined in admin settings (SettingService 'coupons':
 * code, discount_type percentage|flat, value, min_order, is_active).
 * This service validates a code against the cart subtotal server-side.
 */
class CouponService
{
    /**
     * @return array{coupon: ?array, discount: float, error: ?string}
     */
    public function evaluate(?string $code, float $subtotal): array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return ['coupon' => null, 'discount' => 0.0, 'error' => null];
        }

        $coupon = null;
        foreach ((array) SettingService::get('coupons', []) as $candidate) {
            if (strtoupper((string) ($candidate['code'] ?? '')) === $code) {
                $coupon = $candidate;
                break;
            }
        }

        if (! $coupon || empty($coupon['is_active'])) {
            return ['coupon' => null, 'discount' => 0.0, 'error' => 'This coupon code is not valid.'];
        }

        $minOrder = (float) ($coupon['min_order'] ?? 0);
        if ($subtotal < $minOrder) {
            return ['coupon' => null, 'discount' => 0.0,
                'error' => "Coupon {$code} needs a minimum order of \u{20B9}".number_format($minOrder, 2).'.'];
        }

        $value = (float) ($coupon['value'] ?? 0);
        $discount = ($coupon['discount_type'] ?? '') === 'percentage'
            ? $subtotal * min($value, 100) / 100
            : $value;

        return ['coupon' => $coupon, 'discount' => round(min($discount, $subtotal), 2), 'error' => null];
    }
}
