<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CouponService;
use App\Services\PaymentService;
use App\Services\SettingService;
use App\Support\OrderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BUG-065 regression tests for the payments/checkout re-audit fixes
 * (BUG-033/034/038-043/058-061, BUG-023 partial, storefront residuals).
 * Settings state is file-backed, so it is backed up/restored.
 */
class RemainingPaymentsFixesTest extends TestCase
{
    use RefreshDatabase;

    private ?string $settingsBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $path = storage_path('app/settings.json');
        $this->settingsBackup = File::exists($path) ? File::get($path) : null;
        File::delete($path);
        config(['services.razorpay.key' => null, 'services.razorpay.secret' => null,
            'services.razorpay.webhook_secret' => null]);
    }

    protected function tearDown(): void
    {
        $path = storage_path('app/settings.json');
        if ($this->settingsBackup === null) {
            File::delete($path);
        } else {
            File::put($path, $this->settingsBackup);
        }
        parent::tearDown();
    }

    private function makeVariant(int $stock = 10, bool $productActive = true, bool $categoryActive = true, float $price = 200): ProductVariant
    {
        $category = Category::create([
            'name' => 'Cat ' . uniqid(), 'slug' => 'cat-' . uniqid(), 'is_active' => $categoryActive,
        ]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Pickle ' . uniqid(),
            'slug' => 'pickle-' . uniqid(), 'is_active' => $productActive,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id, 'weight_value' => '500g',
            'sku' => 'SKU-' . uniqid(), 'price' => $price,
            'stock_quantity' => $stock, 'is_default' => true,
        ]);
    }

    private function makeOrder(array $overrides = [], ?ProductVariant $variant = null, int $qty = 1): Order
    {
        $order = Order::create(array_merge([
            'order_number' => 'ORD-TEST-' . strtoupper(uniqid()),
            'customer_name' => 'Test Customer',
            'customer_email' => 'buyer@example.com',
            'customer_phone' => '9988776655',
            'shipping_address' => '1 Test Street',
            'city' => 'Jaipur', 'state' => 'Rajasthan', 'postal_code' => '302001',
            'subtotal' => 200, 'shipping_fee' => 0, 'discount_amount' => 0,
            'total_amount' => 200,
            'payment_method' => 'online_upi',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ], $overrides));

        if ($variant) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id, 'product_name' => 'Pickle',
                'variant_weight' => '500g', 'unit_price' => 200,
                'quantity' => $qty, 'total_price' => 200 * $qty,
            ]);
        }

        return $order;
    }

    private function checkoutPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Priya Patel',
            'customer_email' => 'priya@example.com',
            'customer_phone' => '9988776655',
            'shipping_address' => '12 Lotus Court',
            'city' => 'Ahmedabad', 'state' => 'Gujarat', 'postal_code' => '380001',
            'payment_method' => 'cod',
        ], $overrides);
    }

    // BUG-034: delivered orders cannot be cancelled; cancelled orders
    // cannot be resurrected by verify or COD switch.
    public function test_payment_actions_enforce_order_state_machine(): void
    {
        $owner = User::factory()->create();
        $variant = $this->makeVariant(stock: 5);

        $delivered = $this->makeOrder([
            'user_id' => $owner->id, 'payment_method' => 'cod',
            'order_status' => 'delivered',
        ], $variant, 2);
        $this->actingAs($owner)->post('/payment/' . $delivered->order_number . '/cancel')
            ->assertRedirect();
        $this->assertSame('delivered', $delivered->fresh()->order_status);
        $this->assertSame(5, $variant->fresh()->stock_quantity);

        $cancelled = $this->makeOrder([
            'user_id' => $owner->id, 'order_status' => 'cancelled',
            'payment_status' => 'failed',
            'gateway_order_id' => 'order_sbx_test123',
            'gateway_amount' => 20000, 'gateway_currency' => 'INR',
        ]);
        $token = hash_hmac('sha256', $cancelled->order_number . '|order_sbx_test123', config('app.key'));
        $this->actingAs($owner)->post('/payment/' . $cancelled->order_number . '/verify', [
            'gateway_order_id' => 'order_sbx_test123', 'sandbox_token' => $token,
        ]);
        $this->assertSame('cancelled', $cancelled->fresh()->order_status);
        $this->assertNotSame('paid', $cancelled->fresh()->payment_status);

        $this->actingAs($owner)->post('/payment/' . $cancelled->order_number . '/cod');
        $this->assertSame('cancelled', $cancelled->fresh()->order_status);
        $this->assertSame('online_upi', $cancelled->fresh()->payment_method);
    }

    // BUG-033: expiry cancels and restocks exactly once.
    public function test_expired_unpaid_order_releases_stock_once(): void
    {
        $variant = $this->makeVariant(stock: 3); // 2 already reserved
        $order = $this->makeOrder(['expires_at' => now()->subMinute()], $variant, 2);

        $this->artisan('orders:expire-unpaid')->assertExitCode(0);
        $this->assertSame('cancelled', $order->fresh()->order_status);
        $this->assertSame(5, $variant->fresh()->stock_quantity);

        $this->artisan('orders:expire-unpaid')->assertExitCode(0);
        $this->assertSame(5, $variant->fresh()->stock_quantity);
    }

    // BUG-038: COD switch respects enable_cod.
    public function test_cod_switch_respects_enable_cod_setting(): void
    {
        $owner = User::factory()->create();
        $order = $this->makeOrder(['user_id' => $owner->id]);
        SettingService::update(['enable_cod' => false]);

        $this->actingAs($owner)->post('/payment/' . $order->order_number . '/cod')
            ->assertSessionHas('error');
        $this->assertSame('online_upi', $order->fresh()->payment_method);

        SettingService::update(['enable_cod' => true]);
        $this->actingAs($owner)->post('/payment/' . $order->order_number . '/cod');
        $this->assertSame('cod', $order->fresh()->payment_method);
    }

    // BUG-041: coupon limits, expiry, first-order, max cap, placeholder.
    public function test_coupon_abuse_controls(): void
    {
        SettingService::update(['coupons' => [
            ['code' => 'FIRST10', 'discount_type' => 'percentage', 'value' => 10,
                'min_order' => 0, 'is_active' => true, 'first_order_only' => true,
                'per_customer_limit' => 1, 'max_discount' => 50],
            ['code' => 'OLDCODE', 'discount_type' => 'flat', 'value' => 10,
                'min_order' => 0, 'is_active' => true,
                'expires_at' => now()->subDay()->toDateTimeString()],
            ['code' => 'CAPPED', 'discount_type' => 'flat', 'value' => 10,
                'min_order' => 0, 'is_active' => true, 'usage_limit' => 1,
                'per_customer_limit' => 0],
        ]]);
        $coupons = app(CouponService::class);
        $identity = ['email' => 'buyer@example.com', 'phone' => '9988776655'];

        // Max-discount cap: 10% of 1000 = 100, capped to 50.
        $this->assertSame(50.0, $coupons->evaluate('FIRST10', 1000, $identity)['discount']);
        // Expired code is invalid.
        $this->assertNotNull($coupons->evaluate('OLDCODE', 1000, $identity)['error']);

        $this->makeOrder(['coupon_code' => 'FIRST10']);
        $this->makeOrder(['coupon_code' => 'CAPPED', 'customer_email' => 'other@example.com',
            'customer_phone' => '9876543210']);

        // Per-customer + first-order: same identity cannot reuse.
        $this->assertNotNull($coupons->evaluate('FIRST10', 1000, $identity)['error']);
        // Global usage limit reached.
        $this->assertNotNull($coupons->evaluate('CAPPED', 1000,
            ['email' => 'new@example.com', 'phone' => '9123456780'])['error']);

        foreach (['cart/index', 'checkout/index'] as $view) {
            $blade = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertStringNotContainsString('placeholder="e.g. WELCOME10"', $blade);
        }
    }

    // BUG-040: webhook fail-closed, bad signature, captured settles
    // idempotently, authorized does not settle.
    public function test_razorpay_webhook(): void
    {
        $order = $this->makeOrder([
            'gateway_order_id' => 'order_live123',
            'gateway_amount' => 20000, 'gateway_currency' => 'INR',
        ]);
        $payload = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_123', 'order_id' => 'order_live123',
                'amount' => 20000, 'currency' => 'INR', 'status' => 'captured',
            ]]],
        ]);

        // Unset secret fails closed.
        $this->call('POST', '/api/webhooks/razorpay', [], [], [],
            ['CONTENT_TYPE' => 'application/json'], $payload)->assertStatus(503);

        config(['services.razorpay.webhook_secret' => 'test-webhook-secret']);
        $sign = fn (string $body) => hash_hmac('sha256', $body, 'test-webhook-secret');

        $this->call('POST', '/api/webhooks/razorpay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => 'bad'],
            $payload)->assertStatus(400);
        $this->assertNotSame('paid', $order->fresh()->payment_status);

        $this->call('POST', '/api/webhooks/razorpay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $sign($payload)],
            $payload)->assertOk()->assertJsonPath('status', 'settled');
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('processing', $order->fresh()->order_status);

        // Duplicate delivery is idempotent.
        $this->call('POST', '/api/webhooks/razorpay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $sign($payload)],
            $payload)->assertOk()->assertJsonPath('status', 'duplicate');

        // Authorized never settles.
        $order2 = $this->makeOrder([
            'gateway_order_id' => 'order_live456',
            'gateway_amount' => 20000, 'gateway_currency' => 'INR',
        ]);
        $authPayload = json_encode([
            'event' => 'payment.authorized',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_456', 'order_id' => 'order_live456',
                'amount' => 20000, 'currency' => 'INR', 'status' => 'authorized',
            ]]],
        ]);
        $this->call('POST', '/api/webhooks/razorpay', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $sign($authPayload)],
            $authPayload)->assertOk();
        $this->assertNotSame('paid', $order2->fresh()->payment_status);
    }

    // BUG-040: browser verify with authorized (not captured) payment
    // does not mark paid; captured does.
    public function test_verify_requires_captured_payment(): void
    {
        config(['services.razorpay.key' => 'rzp_test_abc',
            'services.razorpay.secret' => 'test-secret']);
        $owner = User::factory()->create();
        $order = $this->makeOrder([
            'user_id' => $owner->id,
            'gateway_order_id' => 'order_rzp1',
            'gateway_amount' => 20000, 'gateway_currency' => 'INR',
        ]);
        $signature = hash_hmac('sha256', 'order_rzp1|pay_rzp1', 'test-secret');

        Http::fakeSequence('api.razorpay.com/*')
            ->push(['id' => 'pay_rzp1', 'order_id' => 'order_rzp1', 'amount' => 20000,
                'currency' => 'INR', 'status' => 'authorized'])
            ->push(['id' => 'pay_rzp1', 'order_id' => 'order_rzp1', 'amount' => 20000,
                'currency' => 'INR', 'status' => 'captured']);
        $this->actingAs($owner)->post('/payment/' . $order->order_number . '/verify', [
            'razorpay_order_id' => 'order_rzp1', 'razorpay_payment_id' => 'pay_rzp1',
            'razorpay_signature' => $signature,
        ]);
        $this->assertNotSame('paid', $order->fresh()->payment_status);

        $this->actingAs($owner)->post('/payment/' . $order->order_number . '/verify', [
            'razorpay_order_id' => 'order_rzp1', 'razorpay_payment_id' => 'pay_rzp1',
            'razorpay_signature' => $signature,
        ]);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    // BUG-042: test keys are not live in production; sandbox is off.
    public function test_test_keys_and_sandbox_refused_in_production(): void
    {
        $service = app(PaymentService::class);
        $this->app['env'] = 'production';
        config(['app.debug' => false,
            'services.razorpay.key' => 'rzp_test_abc',
            'services.razorpay.secret' => 'secret']);
        $this->assertFalse($service->isLiveConfigured());
        $this->assertFalse($service->isSandboxAllowed());

        config(['services.razorpay.key' => 'rzp_live_abc']);
        $this->assertTrue($service->isLiveConfigured());
    }

    // BUG-039/060: tracking grant does not open invoice; unknown and
    // not-yours orders are the same 404.
    public function test_signed_link_scope_and_uniform_404(): void
    {
        $order = $this->makeOrder();

        $this->get('/order-confirmed/ORD-DOES-NOT-EXIST')->assertNotFound();
        $this->get('/order-confirmed/' . $order->order_number)->assertNotFound();
        $this->get('/orders/' . $order->order_number . '/invoice')->assertNotFound();

        $this->post('/track-order', [
            'order_number' => $order->order_number, 'contact' => 'buyer@example.com',
        ])->assertOk();
        // Tracking scope must not widen to invoice/confirmation.
        $this->get('/orders/' . $order->order_number . '/invoice')->assertNotFound();
        $this->get('/order-confirmed/' . $order->order_number)->assertNotFound();

        // Confirmation signed link grants confirmation only.
        $this->get(OrderAccess::confirmationUrl($order))->assertOk();
        $this->get('/orders/' . $order->order_number . '/invoice')->assertNotFound();
    }

    // BUG-058: double-submit with one idempotency token = one order.
    public function test_checkout_double_submit_is_idempotent(): void
    {
        $variant = $this->makeVariant(stock: 10);
        $payload = $this->checkoutPayload(['idempotency_token' => 'token-abc-123']);

        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 2]]])
            ->post('/checkout', $payload)->assertRedirect();
        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 2]]])
            ->post('/checkout', $payload)->assertRedirect();

        $this->assertSame(1, Order::where('customer_email', 'priya@example.com')->count());
        $this->assertSame(8, $variant->fresh()->stock_quantity);
        // BUG-060: high-entropy order number suffix.
        $order = Order::first();
        $this->assertMatchesRegularExpression('/^ORD-\d{6}-[A-Z0-9]{10}$/', $order->order_number);
        $this->assertNotNull($order->expires_at);
    }

    // BUG-023/033: guest open-order cap and checkout throttle.
    public function test_guest_open_order_cap_and_checkout_throttle(): void
    {
        $variant = $this->makeVariant(stock: 50);
        for ($i = 0; $i < 3; $i++) {
            $this->makeOrder(['customer_email' => 'priya@example.com']);
        }
        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]])
            ->post('/checkout', $this->checkoutPayload())
            ->assertSessionHas('error');
        $this->assertSame(3, Order::where('customer_email', 'priya@example.com')->count());

        // 5 attempts per 10 min per IP+contact, then 429.
        $statuses = [];
        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $this->post('/checkout', $this->checkoutPayload([
                'customer_email' => 'throttle@example.com',
                'customer_phone' => '9123456780',
            ]))->getStatusCode();
        }
        $this->assertSame(429, end($statuses));
    }

    // Storefront residual: cart-add rejects inactive category/product.
    public function test_cart_add_rejects_inactive_product_and_category(): void
    {
        $inactiveCategory = $this->makeVariant(categoryActive: false);
        $this->postJson('/cart/add', ['variant_id' => $inactiveCategory->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('success', false);

        $inactiveProduct = $this->makeVariant(productActive: false);
        $this->postJson('/cart/add', ['variant_id' => $inactiveProduct->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('success', false);

        $active = $this->makeVariant();
        $this->postJson('/cart/add', ['variant_id' => $active->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('success', true);
    }

    // BUG-061: packaging charge applied; zero-total order needs no gateway.
    public function test_packaging_charge_and_zero_total_order(): void
    {
        $variant = $this->makeVariant(stock: 10, price: 200);
        SettingService::update(['packaging_charge' => 20, 'free_shipping_min' => 0]);

        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]])
            ->post('/checkout', $this->checkoutPayload())->assertRedirect();
        $order = Order::latest()->first();
        $this->assertSame('20.00', (string) $order->packaging_fee);
        $this->assertSame('220.00', (string) $order->total_amount);

        SettingService::update([
            'packaging_charge' => 0,
            'coupons' => [['code' => 'FULL100', 'discount_type' => 'percentage',
                'value' => 100, 'min_order' => 0, 'is_active' => true,
                'per_customer_limit' => 0]],
        ]);
        $this->withSession(['cart' => [$variant->id => ['variant_id' => $variant->id, 'quantity' => 1]]])
            ->post('/checkout', $this->checkoutPayload([
                'customer_email' => 'zero@example.com', 'customer_phone' => '9123456780',
                'payment_method' => 'online_upi', 'coupon_code' => 'FULL100',
            ]))->assertRedirect();
        $zero = Order::where('customer_email', 'zero@example.com')->first();
        $this->assertSame('0.00', (string) $zero->total_amount);
        $this->assertSame('paid', $zero->payment_status);
        $this->assertSame('processing', $zero->order_status);
    }

    // BUG-066 residual: failed() reason is bounded.
    public function test_failed_reason_is_bounded(): void
    {
        $owner = User::factory()->create();
        $order = $this->makeOrder(['user_id' => $owner->id]);

        $response = $this->actingAs($owner)
            ->post('/payment/' . $order->order_number . '/failed', [
                'reason' => str_repeat('x', 5000),
            ]);
        $response->assertSessionHas('error');
        $this->assertLessThanOrEqual(200, mb_strlen(session('error')));
        $this->assertSame('failed', $order->fresh()->payment_status);
    }

    // BUG-038: invoice contains no fabricated GST split.
    public function test_invoice_has_no_fabricated_gst(): void
    {
        $owner = User::factory()->create();
        $variant = $this->makeVariant();
        $order = $this->makeOrder(['user_id' => $owner->id], $variant);

        $response = $this->actingAs($owner)->get('/orders/' . $order->order_number . '/invoice');
        $response->assertOk();
        $response->assertDontSee('Included GST (5%)');
        $response->assertDontSee('Central GST (CGST)');
        $response->assertDontSee('08AABCA1234F1Z8');
        $response->assertSee('No separate tax amount has been added');
    }
}
