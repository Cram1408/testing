<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\SettingService;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    /** Spice profiles present in the seeded catalog (BUG-066). */
    public const SPICE_LEVELS = [
        'Mild', 'Medium', 'Spicy', 'Extra Spicy',
        'Sweet & Tangy', 'Sweet & Cool', 'Tangy & Salty', 'Aromatic & Refreshing',
    ];

    private const SORTS = ['popular', 'price_low', 'price_high', 'newest'];

    public function index(Request $request)
    {
        // BUG-050: malformed (array) filter params must never 500 the
        // shop. Non-string values are ignored, strings are length-capped,
        // and sort is whitelist-only; only these known keys are reflected
        // back into links/pagination.
        $filters = [
            'q' => $this->stringParam($request, 'q', 100),
            'category' => $this->stringParam($request, 'category', 100),
            'spice' => $this->stringParam($request, 'spice', 50),
            'sort' => $this->stringParam($request, 'sort', 20),
        ];
        if (! in_array($filters['sort'], self::SORTS, true)) {
            $filters['sort'] = 'popular';
        }
        $sort = $filters['sort'];

        // BUG-048: counts cover only products the shop can actually show
        // (active product with at least one variant) in active categories.
        $categories = Category::active()
            ->withCount(['products' => fn ($q) => $q->active()->has('variants')])
            ->orderBy('sort_order')
            ->get();

        // BUG-048/049: inactive-category and variant-less products are
        // excluded from the storefront entirely.
        $query = Product::storefrontVisible()->with(['category', 'variants']);

        if ($filters['category'] !== null) {
            $query->whereHas('category', function ($q) use ($filters) {
                $q->where('slug', $filters['category'])->where('is_active', true);
            });
        }

        if ($filters['q'] !== null) {
            // BUG-050: escape LIKE wildcards so "%"/"_" search literally.
            $search = '%' . addcslashes($filters['q'], '%_\\') . '%';
            $query->where(function ($q) use ($search) {
                foreach (['name', 'tagline', 'description', 'ingredients'] as $column) {
                    $q->orWhereRaw("{$column} LIKE ? ESCAPE '\\'", [$search]);
                }
            });
        }

        if ($filters['spice'] !== null) {
            $query->where('spice_level', $filters['spice']);
        }

        switch ($sort) {
            case 'price_low':
            case 'price_high':
                // BUG-061: sort by effective (sale-aware) price, not list.
                $aggregate = $sort === 'price_low' ? 'MIN' : 'MAX';
                $effective = ProductVariant::query()
                    ->selectRaw("{$aggregate}(CASE WHEN sale_price IS NOT NULL AND sale_price > 0 AND sale_price < price THEN sale_price ELSE price END)")
                    ->whereColumn('product_variants.product_id', 'products.id');
                $query->orderBy($effective, $sort === 'price_low' ? 'asc' : 'desc')
                    ->orderBy('products.id');
                break;
            case 'newest':
                $query->latest()->orderByDesc('products.id');
                break;
            default:
                $query->orderByDesc('is_bestseller')->latest()->orderBy('products.id');
                break;
        }

        $products = $query->paginate(9)
            ->appends(array_filter($filters, fn ($v) => $v !== null && $v !== 'popular'));

        $currentCategory = $filters['category'] !== null
            ? Category::active()->where('slug', $filters['category'])->first()
            : null;

        $spiceLevels = self::SPICE_LEVELS;
        $freeShippingMin = (float) SettingService::get('free_shipping_min', 499);
        $totalVisibleProducts = Product::storefrontVisible()->count();

        return view('shop.index', compact(
            'products', 'categories', 'currentCategory', 'sort',
            'filters', 'spiceLevels', 'freeShippingMin', 'totalVisibleProducts'
        ));
    }

    public function show($slug)
    {
        // BUG-048/049: inactive, inactive-category, or variant-less
        // products 404 instead of rendering (or 500ing).
        $product = Product::storefrontVisible()
            ->where('slug', $slug)
            ->with(['category', 'variants'])
            ->firstOrFail();

        $relatedProducts = Product::storefrontVisible()
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->with(['category', 'variants'])
            ->take(4)
            ->get();

        $freeShippingMin = (float) SettingService::get('free_shipping_min', 499);

        return view('shop.show', compact('product', 'relatedProducts', 'freeShippingMin'));
    }

    public function category($slug)
    {
        $category = Category::active()->where('slug', $slug)->firstOrFail();
        return redirect()->route('shop.index', ['category' => $category->slug]);
    }

    private function stringParam(Request $request, string $key, int $maxLength): ?string
    {
        $value = $request->query($key);
        if (! is_string($value)) {
            return null;
        }
        $value = trim(mb_substr($value, 0, $maxLength));

        return $value === '' ? null : $value;
    }
}
