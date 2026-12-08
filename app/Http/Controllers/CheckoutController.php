<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\SettingService;
use App\Support\OrderAccess;
use App\Support\ValidationRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    protected CartService $cartService;

    public function __construct(CartService $cartService)
    {
        $this->cartService = $cartService;
    }

    public function index(Request $request, CouponService $coupons)
    {
        $items = $this->cartService->getItems();
        if (empty($items)) {
            return redirect()->route('shop.index')->with('info', 'Your cart is empty. Please add items before checking out.');
        }

        $subtotal = $this->cartService->getSubtotal();
        $shipping = $this->cartService->getShippingFee();
        // BUG-015: preview a coupon carried over from the cart page.
        $couponCode = strtoupper(trim((string) $request->query('coupon_code', old('coupon_code', ''))));
        $couponResult = $coupons->evaluate($couponCode, $subtotal);
        $discount = $couponResult['discount'];
        $couponError = $couponResult['error'];
        $total = round($subtotal + $shipping - $discount, 2);
        $user = auth()->user();

        return view('checkout.index', compact('items', 'subtotal', 'shipping', 'discount', 'couponCode', 'couponError', 'total', 'user'));
    }

    public function process(Request $request, CouponService $coupons)
    {
        $items = $this->cartService->getItems();
        if (empty($items)) {
            return redirect()->route('shop.index')->with('error', 'Your cart is empty.');
        }

        // BUG-016: only offer/accept payment methods enabled in store settings.
        // 'card' is grouped under the online/UPI toggle in the checkout UI.
        $allowedMethods = [];
        if (SettingService::get('enable_online_upi', true)) {
            $allowedMethods = array_merge($allowedMethods, ['online_upi', 'card']);
        }
        if (SettingService::get('enable_cod', true)) {
            $allowedMethods[] = 'cod';
        }

        $validated = $request->validate(
            array_merge(
                ValidationRules::name('customer_name'),
                [
                    'customer_email'   => 'required|email|max:100',
                    'shipping_address' => 'required|string|max:255',
                    'payment_method'   => ['required', Rule::in($allowedMethods)],
                    'coupon_code'      => 'nullable|string|max:20',
                    'notes'            => 'nullable|string|max:500',
                ],
                ValidationRules::phone('customer_phone', true),
                ValidationRules::addressFields(true)
            ),
            ValidationRules::commonMessages('customer_name', 'customer_phone')
        );

        $subtotal = $this->cartService->getSubtotal();
        $shipping = $this->cartService->getShippingFee();
        // BUG-015: validate coupon server-side; shipping is on pre-discount subtotal.
        $couponResult = $coupons->evaluate($validated['coupon_code'] ?? null, $subtotal);
        if ($couponResult['error']) {
            throw ValidationException::withMessages(['coupon_code' => $couponResult['error']]);
        }
        $discount = $couponResult['discount'];
        $couponCode = $couponResult['coupon']['code'] ?? null;
        $total = round($subtotal + $shipping - $discount, 2);

        // Database transaction to guarantee consistency and stock deduction
        try {
            $order = DB::transaction(function () use ($validated, $items, $subtotal, $shipping, $discount, $couponCode, $total) {
                // Generate unique order number
                $orderNumber = 'ORD-' . date('Ym') . '-' . strtoupper(Str::random(5));

                $order = Order::create([
                    'order_number' => $orderNumber,
                    'user_id' => auth()->id(),
                    'customer_name' => $validated['customer_name'],
                    'customer_email' => $validated['customer_email'],
                    'customer_phone' => $validated['customer_phone'],
                    'shipping_address' => $validated['shipping_address'],
                    'city' => $validated['city'],
                    'state' => $validated['state'],
                    'postal_code' => $validated['postal_code'],
                    'subtotal' => $subtotal,
                    'shipping_fee' => $shipping,
                    'discount_amount' => $discount,
                    'coupon_code' => $couponCode,
                    'total_amount' => $total,
                    'payment_method' => $validated['payment_method'],
                    'payment_status' => 'pending',
                    'order_status' => 'pending',
                    'notes' => $validated['notes'] ?? null,
                ]);

                foreach ($items as $item) {
                    $variant = ProductVariant::lockForUpdate()->find($item['variant_id']);
                    if (!$variant || $variant->stock_quantity < $item['quantity']) {
                        throw new \Exception("Sorry, {$item['name']} ({$item['weight']}) has insufficient stock available.");
                    }

                    // Decrement stock
                    $variant->decrement('stock_quantity', $item['quantity']);

                    // Create order item
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'product_variant_id' => $item['variant_id'],
                        'product_name' => $item['name'],
                        'variant_weight' => $item['weight'],
                        'unit_price' => $item['price'],
                        'quantity' => $item['quantity'],
                        'total_price' => $item['total'],
                        'image' => $item['image'],
                    ]);
                }

                return $order;
            });

            // BUG-008/009: the placing session (guest or logged-in) is
            // granted access to this order; the redirect is also a
            // signed, expiring link so the flow survives a lost session.
            OrderAccess::grant($request, $order->order_number, actions: true);

            if ($order->payment_method !== 'cod') {
                return redirect(OrderAccess::paymentUrl($order));
            }

            $this->cartService->clear();

            return redirect(OrderAccess::confirmationUrl($order))
                ->with('success', 'Thank you! Your order has been placed successfully.');

        } catch (\Exception $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    public function confirmation(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with(['items.product', 'items.variant'])->firstOrFail();

        // BUG-009: no PII for a bare order number.
        abort_unless(OrderAccess::canView($request, $order), 403);
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number);
        }

        return view('checkout.confirmation', compact('order'));
    }

    public function invoice(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with(['items.product', 'items.variant'])->firstOrFail();

        abort_unless(OrderAccess::canView($request, $order), 403);
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number);
        }

        return view('orders.invoice', compact('order'));
    }
}
