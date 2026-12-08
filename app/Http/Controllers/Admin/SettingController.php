<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SettingController extends Controller
{
    /**
     * Show Website Settings form.
     */
    public function index()
    {
        $settings = SettingService::all();
        return view('admin.settings.index', compact('settings'));
    }

    /**
     * Update Website Settings.
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'store_name'            => 'required|string|max:100',
            'store_tagline'         => 'nullable|string|max:200',
            'support_email'         => 'required|email|max:100',
            'support_phone'         => 'required|string|max:30',
            'store_address'         => 'required|string|max:255',
            'gstin_number'          => 'nullable|string|max:50',
            'fssai_number'          => 'nullable|string|max:50',
            'free_shipping_min'     => 'required|numeric|min:0|max:1000000',
            'standard_shipping_fee' => 'required|numeric|min:0|max:100000',
            'delivery_estimate'     => 'nullable|string|max:100',
            'announcement_active'   => 'nullable|boolean',
            'announcement_badge'    => 'nullable|string|max:50',
            'announcement_text'     => 'nullable|string|max:255',
            'enable_cod'            => 'nullable|boolean',
            'enable_online_upi'     => 'nullable|boolean',
            'new_coupon_code'       => 'nullable|string|max:20',
            'new_coupon_type'       => 'nullable|in:percentage,flat',
            'new_coupon_val'        => 'nullable|numeric|min:1|max:100000',
            'new_coupon_min'        => 'nullable|numeric|min:0|max:1000000',
            // BUG-041 coupon abuse controls (all optional).
            'new_coupon_expires_at' => 'nullable|date',
            'new_coupon_usage_limit' => 'nullable|integer|min:0|max:1000000',
            'new_coupon_per_customer_limit' => 'nullable|integer|min:0|max:1000',
            'new_coupon_max_discount' => 'nullable|numeric|min:0|max:1000000',
            'new_coupon_first_order_only' => 'nullable|boolean',
            'packaging_charge'      => 'nullable|numeric|min:0|max:100000',
        ]);

        $settingsData = [
            'store_name'            => $validated['store_name'],
            'store_tagline'         => $validated['store_tagline'] ?? '',
            'support_email'         => $validated['support_email'],
            'support_phone'         => $validated['support_phone'],
            'store_address'         => $validated['store_address'],
            'gstin_number'          => $validated['gstin_number'] ?? '',
            'fssai_number'          => $validated['fssai_number'] ?? '',
            'free_shipping_min'     => (float) $validated['free_shipping_min'],
            'standard_shipping_fee' => (float) $validated['standard_shipping_fee'],
            'delivery_estimate'     => $validated['delivery_estimate'] ?? '3 - 5 business days',
            'announcement_active'   => $request->boolean('announcement_active'),
            'announcement_badge'    => $validated['announcement_badge'] ?? "Dadi's Secret",
            'announcement_text'     => $validated['announcement_text'] ?? '',
            'enable_cod'            => $request->boolean('enable_cod'),
            'enable_online_upi'     => $request->boolean('enable_online_upi'),
            'packaging_charge'      => (float) ($validated['packaging_charge'] ?? SettingService::get('packaging_charge', 0)),
        ];

        // BUG-062: a partly-filled new coupon is a clean 422 (it used
        // to 500 on a missing type), duplicates are rejected, and a
        // percentage coupon can never exceed 100%.
        $couponFieldsPresent = collect(['new_coupon_code', 'new_coupon_type', 'new_coupon_val', 'new_coupon_min'])
            ->contains(fn ($field) => $request->filled($field));

        if ($couponFieldsPresent) {
            $code = strtoupper(trim((string) ($validated['new_coupon_code'] ?? '')));
            $type = $validated['new_coupon_type'] ?? null;
            $value = $validated['new_coupon_val'] ?? null;

            if ($code === '' || ! preg_match('/^[A-Z0-9_-]+$/', $code)) {
                throw ValidationException::withMessages([
                    'new_coupon_code' => 'Coupon code may only contain letters, numbers, hyphens and underscores.',
                ]);
            }
            if ($type === null) {
                throw ValidationException::withMessages([
                    'new_coupon_type' => 'Choose a coupon type.',
                ]);
            }
            if ($value === null || (float) $value <= 0) {
                throw ValidationException::withMessages([
                    'new_coupon_val' => 'Enter a coupon value greater than zero.',
                ]);
            }
            if ($type === 'percentage' && (float) $value > 100) {
                throw ValidationException::withMessages([
                    'new_coupon_val' => 'A percentage coupon cannot exceed 100%.',
                ]);
            }

            $currentCoupons = SettingService::get('coupons', []);
            foreach ($currentCoupons as $existing) {
                if (strtoupper((string) ($existing['code'] ?? '')) === $code) {
                    throw ValidationException::withMessages([
                        'new_coupon_code' => 'A coupon with this code already exists.',
                    ]);
                }
            }

            $currentCoupons[] = [
                'code'          => $code,
                'discount_type' => $type,
                'value'         => (float) $value,
                'min_order'     => (float) ($validated['new_coupon_min'] ?? 0),
                'is_active'     => true,
                'description'   => ($type === 'percentage' ? $value . '% off' : 'Flat ₹' . $value . ' off'),
                // BUG-041: blank per-customer limit defaults to 1 in
                // CouponService; explicit 0 means unlimited.
                'expires_at'         => $validated['new_coupon_expires_at'] ?? null,
                'usage_limit'        => isset($validated['new_coupon_usage_limit']) ? (int) $validated['new_coupon_usage_limit'] : null,
                'per_customer_limit' => isset($validated['new_coupon_per_customer_limit']) ? (int) $validated['new_coupon_per_customer_limit'] : null,
                'first_order_only'   => $request->boolean('new_coupon_first_order_only'),
                'max_discount'       => isset($validated['new_coupon_max_discount']) ? (float) $validated['new_coupon_max_discount'] : null,
            ];
            $settingsData['coupons'] = $currentCoupons;
        }

        try {
            SettingService::update($settingsData);
        } catch (RuntimeException $e) {
            // BUG-052: corrupt settings state fails closed.
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Website settings and storefront policies updated successfully.');
    }

    /**
     * Delete or toggle an active coupon.
     */
    public function removeCoupon(Request $request, string $code)
    {
        $currentCoupons = SettingService::get('coupons', []);
        $updated = array_values(array_filter($currentCoupons, fn ($c) => strtoupper((string) ($c['code'] ?? '')) !== strtoupper($code)));

        try {
            SettingService::update(['coupons' => $updated]);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Coupon {$code} removed successfully.");
    }
}
