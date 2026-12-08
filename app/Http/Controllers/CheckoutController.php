<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\PaymentService;
use App\Services\SettingService;
use App\Support\OrderAccess;
use App\Support\ValidationRules;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
        $packaging = $this->cartService->getPackagingFee();

        // BUG-015/041: preview a coupon carried over from the cart
        // page. Preview is rate-limited per IP so it cannot be used
        // to enumerate codes, and identity limits are checked for
        // logged-in customers (guests are checked at order placement,
        // when email/phone are known).
        $couponCode = strtoupper(trim((string) $request->query('coupon_code', old('coupon_code', ''))));
        if ($couponCode !== '' && RateLimiter::tooManyAttempts('coupon-preview:'.$request->ip(), 20)) {
            $couponResult = ['coupon' => null, 'discount' => 0.0,
                'error' => 'Too many coupon attempts. Please wait a minute and try again.'];
        } else {
            if ($couponCode !== '') {
                RateLimiter::hit('coupon-preview:'.$request->ip(), 60);
            }
            $couponResult = $coupons->evaluate($couponCode, $subtotal, [
                'user_id' => auth()->id(),
                'email' => auth()->user()?->email,
                'phone' => auth()->user()?->phone,
            ]);
        }
        $discount = $couponResult['discount'];
        $couponError = $couponResult['error'];
        $total = round($subtotal + $shipping + $packaging - $discount, 2);
        $user = auth()->user();

        // BUG-058: one idempotency token per checkout form render.
        $idempotencyToken = Str::random(48);
        session()->put('checkout_idempotency_token', $idempotencyToken);

        return view('checkout.index', compact(
            'items', 'subtotal', 'shipping', 'packaging', 'discount',
            'couponCode', 'couponError', 'total', 'user', 'idempotencyToken'
        ));
    }

    public function process(Request $request, CouponService $coupons)
    {
        // BUG-058: a replayed/double-submitted checkout returns the
        // order it already created instead of creating a second one
        // (checked before the empty-cart guard, since a successful
        // COD checkout clears the cart).
        $idempotencyToken = (string) $request->input('idempotency_token', '');
        if ($idempotencyToken === '') {
            $idempotencyToken = (string) session()->get('checkout_idempotency_token', '');
        }
        $idempotencyHash = $idempotencyToken !== ''
            ? hash('sha256', $idempotencyToken)
            : null;

        if ($idempotencyHash) {
            $existing = Order::where('idempotency_key_hash', $idempotencyHash)->first();
            if ($existing) {
                return $this->redirectToExistingOrder($request, $existing);
            }
        }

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
                    'idempotency_token' => 'nullable|string|max:100',
                ],
                ValidationRules::phone('customer_phone', true),
                ValidationRules::addressFields(true)
            ),
            ValidationRules::commonMessages('customer_name', 'customer_phone')
        );

        $identity = [
            'user_id' => auth()->id(),
            'email' => $validated['customer_email'],
            'phone' => $validated['customer_phone'],
        ];

        // BUG-023/033: bound open guest orders per contact so fake
        // guest checkouts cannot exhaust stock under a victim's (or
        // any) email/phone. Logged-in customers are accountable to
        // their account and are not capped here.
        if (! auth()->check()) {
            $openGuestOrders = Order::whereNull('user_id')
                ->whereIn('order_status', ['pending', 'processing'])
                ->where('payment_status', '!=', 'paid')
                ->where(function ($q) use ($identity) {
                    $q->whereRaw('LOWER(customer_email) = ?', [strtolower($identity['email'])])
                        ->orWhere('customer_phone', $identity['phone']);
                })
                ->count();

            if ($openGuestOrders >= (int) config('payments.guest_open_order_limit', 3)) {
                return back()->withInput()->with('error',
                    'There are already open orders for this email/phone. Please complete or cancel one before placing another, or contact support.');
            }
        }

        $subtotal = $this->cartService->getSubtotal();
        $shipping = $this->cartService->getShippingFee();
        $packaging = $this->cartService->getPackagingFee();

        // Serialise coupon redemption per code so usage/per-customer
        // limits cannot be raced by parallel checkouts (BUG-041/043).
        $couponLock = null;
        $couponCodeInput = strtoupper(trim((string) ($validated['coupon_code'] ?? '')));
        if ($couponCodeInput !== '') {
            $couponLock = Cache::lock('coupon-redeem:'.$couponCodeInput, 15);
            $couponLock->block(10);
        }

        try {
            // BUG-015/041: validate coupon server-side with identity;
            // shipping is on the pre-discount subtotal.
            $couponResult = $coupons->evaluate($validated['coupon_code'] ?? null, $subtotal, $identity);
            if ($couponResult['error']) {
                throw ValidationException::withMessages(['coupon_code' => $couponResult['error']]);
            }
            $discount = $couponResult['discount'];
            $couponCode = $couponResult['coupon']['code'] ?? null;
            $total = round(max(0, $subtotal + $shipping + $packaging - $discount), 2);

            $order = $this->createOrder($validated, $items, $subtotal, $shipping, $packaging, $discount, $couponCode, $total, $idempotencyHash);
        } catch (QueryException $e) {
            // BUG-058: concurrent double-submit lost the unique-index
            // race — return the winner's order, not a 500.
            if ($idempotencyHash && app(PaymentService::class)->isUniqueViolation($e)) {
                $existing = Order::where('idempotency_key_hash', $idempotencyHash)->first();
                if ($existing) {
                    return $this->redirectToExistingOrder($request, $existing);
                }
            }
            throw $e;
        } catch (\Exception $e) {
            if ($e instanceof ValidationException) {
                throw $e;
            }

            return back()->withInput()->with('error', $e->getMessage());
        } finally {
            $couponLock?->release();
        }

        session()->forget('checkout_idempotency_token');

        // BUG-008/009/039: the placing session is granted scoped,
        // expiring access; redirects are signed, expiring links.
        OrderAccess::grant($request, $order->order_number, actions: true,
            scopes: ['payment', 'confirmation', 'invoice', 'tracking'],
            expiresAt: now()->addHours(24));

        if ($order->payment_status === 'paid') {
            // Zero-total order (BUG-061): nothing to collect.
            $this->cartService->clear();

            return redirect(OrderAccess::confirmationUrl($order))
                ->with('success', 'Thank you! Your order has been placed successfully.');
        }

        if ($order->payment_method !== 'cod') {
            return redirect(OrderAccess::paymentUrl($order));
        }

        $this->cartService->clear();

        return redirect(OrderAccess::confirmationUrl($order))
            ->with('success', 'Thank you! Your order has been placed successfully.');
    }

    private function redirectToExistingOrder(Request $request, Order $existing)
    {
        OrderAccess::grant($request, $existing->order_number, actions: true,
            scopes: ['payment', 'confirmation', 'invoice', 'tracking'],
            expiresAt: now()->addHours(24));

        if ($existing->order_status === 'cancelled') {
            return redirect()->route('cart.index')
                ->with('error', 'This checkout was already submitted and its order was cancelled. Please place a new order.');
        }

        if ($existing->payment_method !== 'cod' && $existing->payment_status !== 'paid') {
            return redirect(OrderAccess::paymentUrl($existing));
        }

        $this->cartService->clear();

        return redirect(OrderAccess::confirmationUrl($existing));
    }

    private function createOrder(array $validated, array $items, float $subtotal, float $shipping, float $packaging, float $discount, ?string $couponCode, float $total, ?string $idempotencyHash): Order
    {
        return DB::transaction(function () use ($validated, $items, $subtotal, $shipping, $packaging, $discount, $couponCode, $total, $idempotencyHash) {
            // BUG-059: lock variants in id order (consistent lock
            // ordering, no cart-order deadlocks) and re-verify each
            // product/category is still active under the lock
            // (BUG-048 residual at checkout time).
            $variantIds = collect($items)->pluck('variant_id')->unique()->sort()->values();
            $variants = ProductVariant::with('product.category')
                ->whereIn('id', $variantIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $variant = $variants->get($item['variant_id']);
                if (! $variant || ! $variant->product || ! $variant->product->is_active
                    || ! $variant->product->category || ! $variant->product->category->is_active) {
                    throw new \Exception("Sorry, {$item['name']} is no longer available.");
                }
                if ($variant->stock_quantity < $item['quantity']) {
                    throw new \Exception("Sorry, {$item['name']} ({$item['weight']}) has insufficient stock available.");
                }
            }

            // BUG-060: 10 random characters (~62^10) instead of 5.
            do {
                $orderNumber = 'ORD-' . date('Ym') . '-' . strtoupper(Str::random(10));
            } while (Order::where('order_number', $orderNumber)->exists());

            $isCod = $validated['payment_method'] === 'cod';
            $zeroTotal = $total <= 0;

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
                'packaging_fee' => $packaging,
                'discount_amount' => $discount,
                'coupon_code' => $couponCode,
                'total_amount' => $total,
                'payment_method' => $validated['payment_method'],
                // BUG-061: a fully-discounted zero-total order has
                // nothing to collect; never send ₹0 to the gateway.
                'payment_status' => $zeroTotal ? 'paid' : 'pending',
                'order_status' => $zeroTotal ? 'processing' : 'pending',
                'notes' => $validated['notes'] ?? null,
                'idempotency_key_hash' => $idempotencyHash,
                // BUG-033: stock reservation window (see config/payments).
                'expires_at' => $zeroTotal ? null : ($isCod
                    ? now()->addHours((int) config('payments.cod_order_expiry_hours', 72))
                    : now()->addMinutes((int) config('payments.online_order_expiry_minutes', 30))),
            ]);

            foreach ($items as $item) {
                $variant = $variants->get($item['variant_id']);
                $variant->decrement('stock_quantity', $item['quantity']);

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
    }

    /** Session grant expiry: 24h, never past the signed link (BUG-039). */
    private static function grantExpiry(Request $request): \Carbon\CarbonInterface
    {
        $cap = now()->addHours(24);
        $link = OrderAccess::linkExpiry($request);

        return $link && $link->lt($cap) ? $link : $cap;
    }

    public function confirmation(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with(['items.product', 'items.variant'])->first();

        // BUG-009/039/060: scoped access; unknown vs not-yours = 404.
        abort_unless($order && OrderAccess::canView($request, $order, 'confirmation'), 404);
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number,
                scopes: ['confirmation'],
                expiresAt: self::grantExpiry($request));
        }

        return view('checkout.confirmation', compact('order'));
    }

    public function invoice(Request $request, $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with(['items.product', 'items.variant'])->first();

        abort_unless($order && OrderAccess::canView($request, $order, 'invoice'), 404);
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number,
                scopes: ['invoice'],
                expiresAt: self::grantExpiry($request));
        }

        return view('orders.invoice', compact('order'));
    }
}
