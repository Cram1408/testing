<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcommerceFlowTest extends TestCase
{
    // BUG-027: the suite used to assume a pre-seeded developer database.
    // Each test now starts from a fresh (in-memory) database and seeds
    // the real catalog, so it passes on a clean checkout.
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_homepage_and_shop_are_accessible(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('AchaarG');

        $shopResponse = $this->get('/shop');
        $shopResponse->assertStatus(200);
        $shopResponse->assertSee('Dadi\'s Special Mango Pickle');
    }

    public function test_product_detail_page_loads_with_variants(): void
    {
        $product = Product::where('slug', 'dadis-special-mango-pickle')->first();
        $this->assertNotNull($product);

        $response = $this->get('/product/' . $product->slug);
        $response->assertStatus(200);
        $response->assertSee('Ingredients');
        $response->assertSee('Choose Weight Size:');
    }

    public function test_cart_and_checkout_flow(): void
    {
        $variant = ProductVariant::where('sku', 'PKL-MNG-500')->first();
        $this->assertNotNull($variant);
        $initialStock = $variant->stock_quantity;

        // 1. Add to Cart
        $cartAdd = $this->post('/cart/add', [
            'variant_id' => $variant->id,
            'quantity' => 2,
        ]);
        $cartAdd->assertSessionHas('cart');

        // 2. View Cart
        $cartPage = $this->get('/cart');
        $cartPage->assertStatus(200);
        $cartPage->assertSee($variant->product->name);

        // 3. Process Checkout
        $checkoutResponse = $this->post('/checkout', [
            'customer_name' => 'Priya Patel',
            'customer_email' => 'priya@example.com',
            // BUG-027: must satisfy the app's own digits:10 / ^[6-9] rule.
            'customer_phone' => '9988776655',
            'shipping_address' => '12 Lotus Court, MG Road',
            'city' => 'Ahmedabad',
            'state' => 'Gujarat',
            'postal_code' => '380001',
            'payment_method' => 'online_upi',
            'notes' => 'Ring doorbell twice',
        ]);

        $checkoutResponse->assertStatus(302);
        
        $order = Order::where('customer_email', 'priya@example.com')->latest()->first();
        $this->assertNotNull($order);
        $this->assertEquals(2, $order->items->first()->quantity);

        // Check stock was decremented
        $variant->refresh();
        $this->assertEquals($initialStock - 2, $variant->stock_quantity);

        // 4. View Order Confirmation
        $confirmPage = $this->get('/order-confirmed/' . $order->order_number);
        $confirmPage->assertStatus(200);
        $confirmPage->assertSee($order->order_number);

        // 5. Track Order
        $trackResponse = $this->post('/track-order', [
            'order_number' => $order->order_number,
            'contact' => 'priya@example.com',
        ]);
        $trackResponse->assertStatus(200);
        $trackResponse->assertSee($order->order_number);
    }

    public function test_admin_portal_access_and_fulfillment(): void
    {
        // BUG-027: create the admin inside the test with a test-only
        // password instead of depending on (or hard-coding) whatever
        // credential the seeder happens to use. super_admin also avoids
        // depending on the file-backed per-module permission store.
        $adminPassword = 'TestAdminPass123!';
        $admin = User::factory()->superAdmin()->create([
            'email' => 'test-admin@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make($adminPassword),
        ]);

        // Guest cannot access admin without login
        $guestAdmin = $this->get('/admin');
        $guestAdmin->assertRedirect(route('admin.login'));

        // Login as admin
        $loginResponse = $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => $adminPassword,
        ]);
        $loginResponse->assertRedirect(route('admin.dashboard'));

        // Access Admin Dashboard
        $dashboardResponse = $this->actingAs($admin)->get('/admin');
        $dashboardResponse->assertStatus(200);
        $dashboardResponse->assertSee('Store Overview');

        // Access Products Management
        $productsResponse = $this->actingAs($admin)->get('/admin/products');
        $productsResponse->assertStatus(200);

        // Access Inventory Management
        $inventoryResponse = $this->actingAs($admin)->get('/admin/inventory');
        $inventoryResponse->assertStatus(200);

        // Access Orders Management
        $ordersResponse = $this->actingAs($admin)->get('/admin/orders');
        $ordersResponse->assertStatus(200);

        // Update Order fulfillment (own order, legitimate transition:
        // processing -> shipped, payment status left unchanged)
        $order = Order::create([
            'order_number' => 'ORD-TEST-0001',
            'customer_name' => 'Test Customer',
            'customer_email' => 'test-customer@example.com',
            'customer_phone' => '9988776655',
            'shipping_address' => '1 Test Street',
            'city' => 'Jaipur',
            'state' => 'Rajasthan',
            'postal_code' => '302001',
            'subtotal' => 100,
            'shipping_fee' => 0,
            'discount_amount' => 0,
            'total_amount' => 100,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'order_status' => 'processing',
        ]);
        $updateOrder = $this->actingAs($admin)->put('/admin/orders/' . $order->id, [
            'order_status' => 'shipped',
            'payment_status' => 'pending',
            'courier_name' => 'Delhivery Express',
            'tracking_number' => 'DEL12345678IN',
        ]);
        $updateOrder->assertSessionHas('success');

        $order->refresh();
        $this->assertEquals('shipped', $order->order_status);
        $this->assertEquals('DEL12345678IN', $order->tracking_number);
    }
}
