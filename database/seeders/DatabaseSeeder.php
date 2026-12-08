<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // BUG-047: production guard. Seeding creates a super-admin and
        // (locally) a demo customer + sample paid order, so it must never
        // run against production by accident. A deliberate first
        // production seed sets SEED_ALLOW_PRODUCTION=true AND a strong
        // SEED_ADMIN_PASSWORD (generated passwords are never printed in
        // production, so they would be unrecoverable there).
        $isProduction = app()->environment('production');
        if ($isProduction && ! filter_var(env('SEED_ALLOW_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new \RuntimeException('Refusing to seed in production. Set SEED_ALLOW_PRODUCTION=true and a strong SEED_ADMIN_PASSWORD to seed deliberately.');
        }
        $seedDemoData = app()->environment(['local', 'testing']);

        // 1. Seed Users (Idempotent)
        //
        // BUG-005 fix: passwords must never be hard-coded in the seeder.
        // The previous values were in the (now public) repository, so they
        // are public knowledge — anyone could log in as the admin. Take
        // them from the environment instead; when no value is set, generate
        // a random one and print it once (never in production), so a fresh
        // seed is never left with a password that anyone can guess.
        // BUG-047: env-provided seed passwords must be at least 12 chars.
        // NOTE: this only affects databases seeded AFTER this change.
        // Any database seeded before it still has the old password — change
        // it (admin panel, or `php artisan tinker` + Hash::make) on every
        // existing deployment. The patch cannot rotate it for you.
        foreach (['SEED_ADMIN_PASSWORD', 'SEED_DEMO_PASSWORD'] as $envKey) {
            $value = env($envKey);
            if ($value && strlen($value) < 12) {
                throw new \InvalidArgumentException("{$envKey} must be at least 12 characters.");
            }
        }
        if ($isProduction && ! env('SEED_ADMIN_PASSWORD')) {
            throw new \RuntimeException('SEED_ADMIN_PASSWORD (min 12 characters) is required when seeding production.');
        }
        $adminPassword = env('SEED_ADMIN_PASSWORD') ?: Str::random(20);
        $demoPassword = env('SEED_DEMO_PASSWORD') ?: Str::random(16);

        $admin = User::firstOrCreate(
            ['email' => 'adminram14@achaarg.com'],
            [
                'name' => 'Store Administrator',
                'password' => Hash::make($adminPassword),
                // BUG-007 fix: the primary admin is a super_admin by role.
                // Super-admin status used to come from a hard-coded email
                // check in User::isSuperAdmin(); it now comes from here.
                'role' => 'super_admin',
                'phone' => '+91 98765 43210',
                'address' => 'Shop 12, Spice Market, Old Heritage Quarter',
                'city' => 'Jaipur',
                'state' => 'Rajasthan',
                'postal_code' => '302001',
            ]
        );

        // BUG-025: 'role' is not mass-assignable, so firstOrCreate() above
        // silently discards it; set it explicitly for a newly seeded admin.
        if ($admin->wasRecentlyCreated) {
            $admin->forceFill(['role' => 'super_admin'])->save();
        }

        if ($admin->wasRecentlyCreated && $this->command) {
            if (env('SEED_ADMIN_PASSWORD')) {
                $this->command->info('Seeded admin: adminram14@achaarg.com (password from SEED_ADMIN_PASSWORD).');
            } elseif (! $isProduction) {
                $this->command->warn('Seeded admin: adminram14@achaarg.com — generated password: ' . $adminPassword);
                $this->command->warn('Save it now; it is not stored anywhere else. Set SEED_ADMIN_PASSWORD in .env to choose your own.');
            }
        }

        // BUG-047: the demo customer exists only for local/testing.
        $customer = null;
        if ($seedDemoData) {
            $customer = User::firstOrCreate(
                ['email' => 'customer@pickles.com'],
                [
                    'name' => 'Aarav Sharma',
                    'password' => Hash::make($demoPassword),
                    'role' => 'customer',
                    'phone' => '+91 98111 22334',
                    'address' => 'Flat 402, Royal Palms Heights, Link Road, Andheri West',
                    'city' => 'Mumbai',
                    'state' => 'Maharashtra',
                    'postal_code' => '400053',
                ]
            );

            if ($customer->wasRecentlyCreated) {
                $customer->forceFill(['role' => 'customer'])->save();
            }

            if ($customer->wasRecentlyCreated && ! env('SEED_DEMO_PASSWORD') && $this->command) {
                $this->command->warn('Seeded demo customer: customer@pickles.com — generated password: ' . $demoPassword);
            }
        }

        // 2. Seed Categories (Idempotent)
        $catPickles = Category::firstOrCreate(
            ['slug' => 'traditional-pickles'],
            [
                'name' => 'Traditional Pickles (Achar)',
                'description' => 'Discover the authentic taste of traditional Indian pickles, crafted using sun-dried ingredients, cold-pressed mustard oil, aromatic spices, and time-honoured family recipes.',
                'image' => 'images/products/mango_pickle.png',
                'is_active' => true,
                'sort_order' => 1,
            ]
        );

        $catSweet = Category::firstOrCreate(
            ['slug' => 'sweet-pickles-murabba'],
            [
                'name' => 'Sweet Pickles & Murabba',
                'description' => 'Glistening Gujarati chunda, honeyed mango murabbas, and sweet-spicy sun-cured delicacies.',
                'image' => 'images/products/sweet_chunda.png',
                'is_active' => true,
                'sort_order' => 2,
            ]
        );

        $catMukhwas = Category::firstOrCreate(
            ['slug' => 'royal-mukhwas'],
            [
                'name' => 'Royal Mukhwas',
                'description' => 'Premium aromatic mouth fresheners, Calcutta paan blends, roasted seeds, and royal after-meal treats.',
                'image' => 'images/products/royal_mukhwas.png',
                'is_active' => true,
                'sort_order' => 3,
            ]
        );

        $catAyurvedic = Category::firstOrCreate(
            ['slug' => 'ayurvedic-digestives'],
            [
                'name' => 'Ayurvedic Digestives & Candies',
                'description' => 'Tangy hing pedas, anardana pachak, and soothing herbal digestive treats crafted for gut wellness.',
                'image' => 'images/products/hing_peda.png',
                'is_active' => true,
                'sort_order' => 4,
            ]
        );

        // 3. Seed Comprehensive Catalog (32 Pickles + 32 Mukhwas)
        $this->call(ProductCatalogSeeder::class);

        // 4. Seed a Sample Order for Testing (Idempotent, local/testing only — BUG-047)
        if (! $seedDemoData || ! $customer) {
            return;
        }
        $order = Order::firstOrCreate(
            ['order_number' => 'ORD-202610-1001'],
            [
                'user_id' => $customer->id,
                'customer_name' => $customer->name,
                'customer_email' => $customer->email,
                'customer_phone' => $customer->phone,
                'shipping_address' => $customer->address,
                'city' => $customer->city,
                'state' => $customer->state,
                'postal_code' => $customer->postal_code,
                'subtotal' => 428.00,
                'shipping_fee' => 0.00, // Free above 400
                'discount_amount' => 0.00,
                'total_amount' => 428.00,
                'payment_method' => 'online_upi',
                'payment_status' => 'paid',
                'order_status' => 'processing',
                'tracking_number' => 'DTDC98234120IN',
                'courier_name' => 'DTDC Express',
                'notes' => 'Please deliver between 10am to 5pm.',
            ]
        );

        $mango500 = ProductVariant::where('sku', 'PKL-MNG-500')->first();
        $mukhwas300 = ProductVariant::where('sku', 'MKH-PCH-300')->first();

        if ($mango500 && $order->items()->count() === 0) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $mango500->product_id,
                'product_variant_id' => $mango500->id,
                'product_name' => $mango500->product->name,
                'variant_weight' => $mango500->weight_value,
                'unit_price' => $mango500->effective_price,
                'quantity' => 1,
                'total_price' => $mango500->effective_price * 1,
                'image' => $mango500->product->image,
            ]);

            if ($mukhwas300) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $mukhwas300->product_id,
                    'product_variant_id' => $mukhwas300->id,
                    'product_name' => $mukhwas300->product->name,
                    'variant_weight' => $mukhwas300->weight_value,
                    'unit_price' => $mukhwas300->effective_price,
                    'quantity' => 1,
                    'total_price' => $mukhwas300->effective_price * 1,
                    'image' => $mukhwas300->product->image,
                ]);
            }
        }
    }
}
