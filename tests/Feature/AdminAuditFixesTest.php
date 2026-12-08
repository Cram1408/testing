<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\AdminRoleService;
use App\Services\JwtService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression tests for the 2026-12-08 admin/super-admin audit fixes.
 * Permission/deactivation/settings state is file-backed, so the real
 * state files are backed up and restored around every test.
 */
class AdminAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private array $stateBackup = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin_permissions.json', 'deactivated_users.json', 'settings.json'] as $file) {
            $path = storage_path('app/' . $file);
            $this->stateBackup[$file] = File::exists($path) ? File::get($path) : null;
            File::delete($path);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->stateBackup as $file => $contents) {
            $path = storage_path('app/' . $file);
            if ($contents === null) {
                File::delete($path);
            } else {
                File::put($path, $contents);
            }
        }

        parent::tearDown();
    }

    private function makeAdmin(array $modules, string $role = 'admin'): User
    {
        $user = User::factory()->create(['role' => $role]);
        AdminRoleService::setPermissions($user->id, $modules, 'Test Admin');

        return $user;
    }

    private function makeOrder(array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD-ADMIN-TEST-' . uniqid(),
            'customer_name' => 'Test Customer',
            'customer_email' => 'buyer@example.com',
            'customer_phone' => '9988776655',
            'shipping_address' => '1 Test Street',
            'city' => 'Jaipur',
            'state' => 'Rajasthan',
            'postal_code' => '302001',
            'subtotal' => 100,
            'shipping_fee' => 0,
            'discount_amount' => 0,
            'total_amount' => 100,
            'payment_method' => 'online_upi',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ], $overrides));
    }

    public function test_customers_only_admin_cannot_manage_super_admin_as_customer(): void
    {
        $super = $this->makeAdmin([], 'super_admin');
        $customersAdmin = $this->makeAdmin(['customers']);

        $this->actingAs($customersAdmin)->get('/admin/customers/' . $super->id)->assertNotFound();
        $this->actingAs($customersAdmin)->post('/admin/customers/' . $super->id . '/toggle')->assertNotFound();
        $this->assertFalse(AdminRoleService::isDeactivated($super->id));
    }

    public function test_last_super_admin_cannot_demote_themselves(): void
    {
        $super = $this->makeAdmin([], 'super_admin');

        $this->actingAs($super)->put('/admin/admins/' . $super->id, [
            'name' => $super->name,
            'email' => $super->email,
            'role_type' => 'admin',
            'role_title' => 'Demoted',
            'modules' => ['dashboard'],
        ])->assertSessionHasErrors('role_type');

        $this->assertSame('super_admin', $super->fresh()->role);
    }

    public function test_customer_account_is_not_reachable_via_admin_management(): void
    {
        $super = $this->makeAdmin([], 'super_admin');
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($super)->get('/admin/admins/' . $customer->id . '/edit')->assertNotFound();
        $this->actingAs($super)->delete('/admin/admins/' . $customer->id)->assertNotFound();
        $this->assertNotNull($customer->fresh());
    }

    public function test_dashboard_requires_dashboard_permission(): void
    {
        $emptyAdmin = $this->makeAdmin([]);
        $this->actingAs($emptyAdmin)->get('/admin')->assertForbidden();

        $ordersAdmin = $this->makeAdmin(['orders']);
        $this->actingAs($ordersAdmin)->get('/admin')->assertRedirect(route('admin.orders.index'));
    }

    public function test_admin_without_orders_permission_cannot_view_or_act_on_orders(): void
    {
        $order = $this->makeOrder();
        $customersAdmin = $this->makeAdmin(['customers']);

        // BUG-060: not-yours and unknown orders are the same 404
        // (no existence oracle); access is still denied.
        $this->actingAs($customersAdmin)
            ->get('/order-confirmed/' . $order->order_number)
            ->assertNotFound();
        $this->actingAs($customersAdmin)
            ->get('/orders/' . $order->order_number . '/invoice')
            ->assertNotFound();
        $this->actingAs($customersAdmin)
            ->post('/payment/' . $order->order_number . '/cancel')
            ->assertNotFound();
    }

    public function test_deactivated_account_gets_no_jwt_and_existing_token_is_rejected(): void
    {
        config(['jwt.secret' => 'test-only-jwt-secret-for-phpunit']);
        $user = User::factory()->create([
            'email' => 'deactivated@example.com',
            'password' => Hash::make('TestPassword123!'),
        ]);
        $token = app(JwtService::class)->generateToken($user);

        AdminRoleService::deactivate($user->id);

        $this->postJson('/api/auth/login', [
            'email' => 'deactivated@example.com',
            'password' => 'TestPassword123!',
        ])->assertForbidden();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_corrupt_state_files_fail_closed(): void
    {
        $admin = $this->makeAdmin(['orders']);
        AdminRoleService::deactivate($admin->id);

        File::put(storage_path('app/deactivated_users.json'), '{corrupt');
        $this->assertTrue(AdminRoleService::isDeactivated($admin->id));

        File::put(storage_path('app/admin_permissions.json'), '{corrupt');
        $this->assertSame([], AdminRoleService::getPermissionsForUser($admin->id));

        File::put(storage_path('app/settings.json'), '{corrupt');
        $settings = SettingService::all();
        $this->assertSame([], $settings['coupons']);
        $this->assertFalse($settings['enable_cod']);
        $this->assertFalse($settings['enable_online_upi']);
    }

    public function test_orders_admin_cannot_manually_mark_online_order_paid(): void
    {
        $order = $this->makeOrder();
        $ordersAdmin = $this->makeAdmin(['orders']);

        $this->actingAs($ordersAdmin)->put('/admin/orders/' . $order->id, [
            'order_status' => 'pending',
            'payment_status' => 'paid',
        ])->assertSessionHasErrors('payment_status');

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_validation_gaps_return_422_not_500(): void
    {
        $super = $this->makeAdmin([], 'super_admin');
        $customer = User::factory()->create(['role' => 'customer']);

        // Junk module + nested array module.
        $this->actingAs($super)->postJson('/admin/admins', [
            'name' => 'Bad Modules',
            'email' => 'bad-modules@example.com',
            'password' => 'TestPassword123!',
            'password_confirmation' => 'TestPassword123!',
            'role_type' => 'admin',
            'role_title' => 'Bad',
            'modules' => [['nested']],
        ])->assertUnprocessable();

        // Permissions for a customer account.
        $this->actingAs($super)->putJson('/admin/roles', [
            'permissions' => [$customer->id => ['orders']],
        ])->assertUnprocessable();

        // Array search input.
        $this->actingAs($super)->getJson('/admin/customers?q[]=x')->assertUnprocessable();
        $this->actingAs($super)->getJson('/admin/reports?period=custom&start_date[]=x')->assertUnprocessable();
    }

    public function test_guest_missing_record_gets_auth_denial_not_404(): void
    {
        $this->delete('/admin/products/999999')->assertRedirect(route('admin.login'));
        $this->post('/admin/customers/999999/toggle')->assertRedirect(route('admin.login'));
        $this->delete('/admin/admins/999999')->assertRedirect(route('admin.login'));
    }
}
