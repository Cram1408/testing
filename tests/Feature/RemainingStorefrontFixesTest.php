<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProductCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Regression tests for the storefront/catalog/seeder/config group:
 * BUG-047, 048, 049, 050, 061, 063, 064, 066.
 */
class RemainingStorefrontFixesTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makeCategory(array $attrs = []): Category
    {
        $this->seq++;

        return Category::create(array_merge([
            'name' => "Category {$this->seq}",
            'slug' => "category-{$this->seq}",
            'is_active' => true,
            'sort_order' => $this->seq,
        ], $attrs));
    }

    private function makeProduct(Category $category, array $attrs = [], ?array $variant = []): Product
    {
        $this->seq++;
        $product = Product::create(array_merge([
            'category_id' => $category->id,
            'name' => "Product {$this->seq}",
            'slug' => "product-{$this->seq}",
            'spice_level' => 'Mild',
            'is_active' => true,
            'is_bestseller' => false,
            'is_featured' => false,
        ], $attrs));

        if ($variant !== null) {
            $product->variants()->create(array_merge([
                'weight_value' => '250g Jar',
                'sku' => "SKU-{$this->seq}",
                'price' => 100,
                'sale_price' => null,
                'stock_quantity' => 10,
                'is_default' => true,
            ], $variant));
        }

        return $product;
    }

    // BUG-050: array params used to 500 the shop (and any layout page).
    public function test_shop_and_home_survive_array_query_params(): void
    {
        $this->makeProduct($this->makeCategory());

        $this->get('/shop?q[]=x&category[]=x&spice[]=x&sort[]=x')->assertOk();
        $this->get('/?q[]=x')->assertOk();
        $this->get('/shop?sort=not-a-sort')->assertOk();
    }

    // BUG-050: % and _ are literal search characters, not wildcards.
    public function test_search_escapes_like_wildcards(): void
    {
        $category = $this->makeCategory();
        $percent = $this->makeProduct($category, ['name' => '100% Mango Pickle']);
        $this->makeProduct($category, ['name' => 'Plain Lemon Pickle']);

        $response = $this->get('/shop?q=' . urlencode('%'))->assertOk();
        $ids = collect($response->viewData('products')->items())->pluck('id')->all();
        $this->assertSame([$percent->id], $ids);

        $response = $this->get('/shop?q=' . urlencode('_'))->assertOk();
        $this->assertSame([], collect($response->viewData('products')->items())->pluck('id')->all());
    }

    // BUG-048/049: inactive category, inactive product, and variant-less
    // product are invisible on home/shop/detail; counts match.
    public function test_inactive_and_variantless_products_are_hidden(): void
    {
        $active = $this->makeCategory();
        $visible = $this->makeProduct($active, ['is_bestseller' => true, 'is_featured' => true]);
        $inactiveProduct = $this->makeProduct($active, ['is_active' => false]);
        $variantless = $this->makeProduct($active, [], null);

        $inactiveCategory = $this->makeCategory(['is_active' => false]);
        $hiddenByCategory = $this->makeProduct($inactiveCategory);

        $shop = $this->get('/shop')->assertOk();
        $ids = collect($shop->viewData('products')->items())->pluck('id')->all();
        $this->assertSame([$visible->id], $ids);
        $this->assertSame(1, $shop->viewData('totalVisibleProducts'));
        $counts = collect($shop->viewData('categories'))->pluck('products_count', 'id');
        $this->assertSame(1, (int) $counts[$active->id]);
        $this->assertArrayNotHasKey($inactiveCategory->id, $counts->all());

        $this->get('/')->assertOk()->assertDontSee($hiddenByCategory->name);
        $this->get('/product/' . $hiddenByCategory->slug)->assertNotFound();
        $this->get('/product/' . $variantless->slug)->assertNotFound();
        $this->get('/product/' . $inactiveProduct->slug)->assertNotFound();
        $this->get('/category/' . $inactiveCategory->slug)->assertNotFound();
        $this->get('/shop?category=' . $inactiveCategory->slug)
            ->assertOk()
            ->assertViewHas('products', fn ($p) => $p->total() === 0);
    }

    // BUG-061: price sort uses effective (sale) price.
    public function test_price_sort_uses_effective_price(): void
    {
        $category = $this->makeCategory();
        $onSale = $this->makeProduct($category, [], ['price' => 100, 'sale_price' => 10]);
        $plain = $this->makeProduct($category, [], ['price' => 50, 'sale_price' => null]);

        $low = $this->get('/shop?sort=price_low')->assertOk();
        $this->assertSame(
            [$onSale->id, $plain->id],
            collect($low->viewData('products')->items())->pluck('id')->all()
        );

        $high = $this->get('/shop?sort=price_high')->assertOk();
        $this->assertSame(
            [$plain->id, $onSale->id],
            collect($high->viewData('products')->items())->pluck('id')->all()
        );
    }

    // BUG-066: every seeded spice profile is filterable.
    public function test_spice_filter_covers_all_catalog_profiles(): void
    {
        $category = $this->makeCategory();
        $cool = $this->makeProduct($category, ['spice_level' => 'Sweet & Cool']);
        $this->makeProduct($category, ['spice_level' => 'Mild']);

        $response = $this->get('/shop?spice=' . urlencode('Sweet & Cool'))->assertOk();
        $this->assertSame(
            [$cool->id],
            collect($response->viewData('products')->items())->pluck('id')->all()
        );
        $this->assertContains('Aromatic & Refreshing', $response->viewData('spiceLevels'));
        $this->assertContains('Tangy & Salty', $response->viewData('spiceLevels'));
    }

    // BUG-063: security headers present; HSTS only on HTTPS.
    public function test_security_headers_are_sent(): void
    {
        $response = $this->get('/shop')->assertOk();
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("object-src 'none'", $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    // BUG-064/049: SKU unique at the DB level; single default variant.
    public function test_sku_unique_index_and_single_default(): void
    {
        $product = $this->makeProduct($this->makeCategory(), [], ['sku' => 'DUP-1']);
        $second = $product->variants()->create([
            'weight_value' => '500g Jar', 'sku' => 'DUP-2', 'price' => 200,
            'stock_quantity' => 5, 'is_default' => false,
        ]);

        $second->update(['is_default' => true]);
        $this->assertFalse($product->variants()->where('sku', 'DUP-1')->first()->is_default);
        $this->assertSame(1, $product->variants()->where('is_default', true)->count());

        $this->expectException(QueryException::class);
        $product->variants()->create([
            'weight_value' => '1kg', 'sku' => 'DUP-1', 'price' => 300,
            'stock_quantity' => 5, 'is_default' => false,
        ]);
    }

    // BUG-064: the integrity migration is idempotent up and down.
    public function test_catalog_integrity_migration_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_08_000001_add_catalog_integrity_constraints.php');
        $migration->up();
        $migration->up();
        $migration->down();
        $migration->down();
        $migration->up();
        $this->assertContains('product_variants_sku_unique', \Illuminate\Support\Facades\Schema::getIndexListing('product_variants'));
    }

    // BUG-047: weak seed passwords are refused before anything is created.
    public function test_seeder_rejects_weak_seed_password(): void
    {
        $original = $_SERVER['SEED_ADMIN_PASSWORD'] ?? null;
        $_ENV['SEED_ADMIN_PASSWORD'] = $_SERVER['SEED_ADMIN_PASSWORD'] = 'short';
        putenv('SEED_ADMIN_PASSWORD=short');
        try {
            $this->expectException(InvalidArgumentException::class);
            (new DatabaseSeeder())->run();
        } finally {
            unset($_ENV['SEED_ADMIN_PASSWORD']);
            if ($original === null) {
                unset($_SERVER['SEED_ADMIN_PASSWORD']);
                putenv('SEED_ADMIN_PASSWORD');
            } else {
                $_SERVER['SEED_ADMIN_PASSWORD'] = $original;
                putenv('SEED_ADMIN_PASSWORD=' . $original);
            }
        }
    }

    // BUG-047: production seeding is refused without the explicit opt-in.
    public function test_seeder_refuses_production_without_opt_in(): void
    {
        $this->app->instance('env', 'production');
        try {
            $this->expectException(RuntimeException::class);
            (new DatabaseSeeder())->run();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    // BUG-047: re-seeding the catalog never resets live stock/prices/copy.
    public function test_reseeding_catalog_preserves_live_edits(): void
    {
        (new ProductCatalogSeeder())->run();

        $variant = ProductVariant::where('sku', 'PKL-MNG-500')->firstOrFail();
        $variant->update(['stock_quantity' => 3, 'price' => 999, 'sale_price' => 888]);
        $variant->product->update(['name' => 'Renamed By Admin', 'is_active' => false]);

        (new ProductCatalogSeeder())->run();

        $variant->refresh();
        $this->assertSame(3, $variant->stock_quantity);
        $this->assertSame('999.00', (string) $variant->price);
        $this->assertSame('Renamed By Admin', $variant->product->name);
        $this->assertFalse($variant->product->is_active);
    }
}
