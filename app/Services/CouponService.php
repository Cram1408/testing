<?php

namespace App\Services;

use App\Models\Order;
use Carbon\Carbon;

/**
 * BUG-015/041: coupons are defined in admin settings (SettingService
 * 'coupons': code, discount_type percentage|flat, value, min_order,
 * is_active, plus the abuse controls below). This service validates
 * a code against the cart subtotal server-side.
 *
 * Abuse controls (BUG-041), all optional per coupon:
 *  - expires_at: after this date/time the code stops working;
 *  - usage_limit: maximum redemptions across all customers;
 *  - per_customer_limit: maximum redemptions per customer identity
 *    (account id, email or phone). Coupons stored without this field
 *    default to 1 so a code can never be reused forever by the same
 *    customer; set it explicitly (0 = unlimited) to allow repeats.
 *  - first_order_only: identity must have no previous order;
 *  - max_discount: cap for percentage coupons.
 *
 * A redemption counts while its order is alive: cancelled orders
 * release the redemption, refunded orders do not restore it.
 */
class CouponService
{
    /**
     * @param  array{user_id?: ?int, email?: ?string, phone?: ?string}  $identity
     * @return array{coupon: ?array, discount: float, error: ?string}
     */
    public function evaluate(?string $code, float $subtotal, array $identity = []): array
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

        // One generic message for unknown/inactive/expired/exhausted
        // codes so preview cannot be used to enumerate valid codes.
        $invalid = ['coupon' => null, 'discount' => 0.0, 'error' => 'This coupon code is not valid.'];

        if (! $coupon || empty($coupon['is_active'])) {
            return $invalid;
        }

        if (! empty($coupon['expires_at'])) {
            try {
                if (Carbon::parse($coupon['expires_at'])->isPast()) {
                    return $invalid;
                }
            } catch (\Throwable) {
                return $invalid;
            }
        }

        $minOrder = (float) ($coupon['min_order'] ?? 0);
        if ($subtotal < $minOrder) {
            return ['coupon' => null, 'discount' => 0.0,
                'error' => "Coupon {$code} needs a minimum order of \u{20B9}".number_format($minOrder, 2).'.'];
        }

        $usageLimit = $coupon['usage_limit'] ?? null;
        if ($usageLimit !== null && (int) $usageLimit > 0
            && $this->redemptionCount($code) >= (int) $usageLimit) {
            return $invalid;
        }

        $hasIdentity = ! empty($identity['user_id']) || ! empty($identity['email']) || ! empty($identity['phone']);
        if ($hasIdentity) {
            // Unset/null defaults to 1; an explicit 0 means unlimited.
            $perCustomer = isset($coupon['per_customer_limit'])
                ? (int) $coupon['per_customer_limit']
                : 1;
            if ($perCustomer > 0
                && $this->redemptionCount($code, $identity) >= $perCustomer) {
                return ['coupon' => null, 'discount' => 0.0,
                    'error' => 'This coupon has already been used the maximum number of times for this customer.'];
            }

            if (! empty($coupon['first_order_only']) && $this->identityHasOrder($identity)) {
                return ['coupon' => null, 'discount' => 0.0,
                    'error' => 'This coupon is only valid on a first order.'];
            }
        }

        $value = (float) ($coupon['value'] ?? 0);
        $discount = ($coupon['discount_type'] ?? '') === 'percentage'
            ? $subtotal * min($value, 100) / 100
            : $value;

        if (! empty($coupon['max_discount']) && (float) $coupon['max_discount'] > 0) {
            $discount = min($discount, (float) $coupon['max_discount']);
        }

        return ['coupon' => $coupon, 'discount' => round(min($discount, $subtotal), 2), 'error' => null];
    }

    /** Live redemptions of a code, optionally for one identity. */
    public function redemptionCount(string $code, ?array $identity = null): int
    {
        $query = Order::where('coupon_code', strtoupper($code))
            ->where('order_status', '!=', 'cancelled');

        if ($identity !== null) {
            $this->scopeToIdentity($query, $identity);
        }

        return $query->count();
    }

    private function identityHasOrder(array $identity): bool
    {
        $query = Order::where('order_status', '!=', 'cancelled');
        $this->scopeToIdentity($query, $identity);

        return $query->exists();
    }

    private function scopeToIdentity($query, array $identity): void
    {
        $query->where(function ($q) use ($identity) {
            $matched = false;
            if (! empty($identity['user_id'])) {
                $q->orWhere('user_id', (int) $identity['user_id']);
                $matched = true;
            }
            if (! empty($identity['email'])) {
                $q->orWhereRaw('LOWER(customer_email) = ?', [strtolower(trim($identity['email']))]);
                $matched = true;
            }
            if (! empty($identity['phone'])) {
                $q->orWhere('customer_phone', trim($identity['phone']));
                $matched = true;
            }
            if (! $matched) {
                $q->whereRaw('1 = 0');
            }
        });
    }
}
