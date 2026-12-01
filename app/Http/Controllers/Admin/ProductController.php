<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $categories = Category::orderBy('name')->get();
        $query = Product::with(['category', 'variants']);

        if ($request->filled('category')) {
            $query->where('category_id', $request->get('category'));
        }

        if ($request->filled('q')) {
            $search = $request->get('q');
            $query->where('name', 'like', "%{$search}%");
        }

        $products = $query->latest()->paginate(10)->withQueryString();

        return view('admin.products.index', compact('products', 'categories'));
    }

    public function create()
    {
        $categories = Category::active()->orderBy('name')->get();
        return view('admin.products.create', compact('categories'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateProduct($request);
        $imagePath = $request->hasFile('image') ? $request->file('image')->store('products', 'public') : null;

        DB::transaction(function () use ($validated, $imagePath, $request) {
            $product = Product::create($this->productAttributes($validated, $request, $imagePath));

            $defaultSet = false;
            foreach ($validated['variants'] as $idx => $v) {
                $isDef = !empty($v['is_default']) || (!$defaultSet && $idx === 0);
                if ($isDef) {
                    $defaultSet = true;
                }

                $product->variants()->create($this->variantAttributes($v, $isDef));
            }
        });

        return redirect()->route('admin.products.index')->with('success', 'Product and variants created successfully.');
    }

    public function edit(Product $product)
    {
        $categories = Category::orderBy('name')->get();
        $product->load('variants');
        return view('admin.products.edit', compact('product', 'categories'));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $this->validateProduct($request, $product->id);

        $imagePath = $product->image;
        if ($request->hasFile('image')) {
            if ($product->image && Storage::disk('public')->exists($product->image)) {
                Storage::disk('public')->delete($product->image);
            }
            $imagePath = $request->file('image')->store('products', 'public');
        }

        DB::transaction(function () use ($validated, $imagePath, $product, $request) {
            $product->update($this->productAttributes($validated, $request, $imagePath));

            $existingVariantIds = [];
            foreach ($validated['variants'] as $v) {
                $attrs = $this->variantAttributes($v, !empty($v['is_default']));

                if (!empty($v['id'])) {
                    $existingVariantIds[] = $v['id'];
                    ProductVariant::where('id', $v['id'])->where('product_id', $product->id)->update($attrs);
                } else {
                    $existingVariantIds[] = $product->variants()->create($attrs)->id;
                }
            }

            $product->variants()->whereNotIn('id', $existingVariantIds)->delete();
        });

        return redirect()->route('admin.products.index')->with('success', 'Product and variants updated successfully.');
    }

    public function destroy(Product $product)
    {
        $product->delete();
        return redirect()->route('admin.products.index')->with('success', 'Product deleted successfully.');
    }

    private function validateProduct(Request $request, ?int $ignoreId = null): array
    {
        $uniqueSlug = $ignoreId ? 'unique:products,slug,' . $ignoreId : 'unique:products,slug';

        return $request->validate([
            'category_id'               => 'required|exists:categories,id',
            'name'                      => 'required|string|max:150',
            'slug'                      => 'nullable|string|max:150|' . $uniqueSlug,
            'tagline'                   => 'nullable|string|max:200',
            'short_description'         => 'nullable|string',
            'description'               => 'nullable|string',
            'ingredients'               => 'nullable|string',
            'spice_level'               => 'nullable|string|max:50',
            'shelf_life'                => 'nullable|string|max:50',
            'storage_instructions'      => 'nullable|string|max:150',
            'image'                     => 'nullable|image|max:2048',
            'is_featured'               => 'nullable|boolean',
            'is_bestseller'             => 'nullable|boolean',
            'is_active'                 => 'nullable|boolean',
            'variants'                  => 'required|array|min:1',
            'variants.*.id'             => 'nullable|integer',
            'variants.*.weight_value'   => 'required|string|max:50',
            'variants.*.sku'            => 'nullable|string|max:50',
            'variants.*.price'          => 'required|numeric|min:0',
            'variants.*.sale_price'     => 'nullable|numeric|min:0',
            'variants.*.stock_quantity' => 'required|integer|min:0',
            'variants.*.is_default'     => 'nullable|boolean',
        ]);
    }

    private function productAttributes(array $validated, Request $request, ?string $imagePath): array
    {
        return [
            'category_id'          => $validated['category_id'],
            'name'                 => $validated['name'],
            'slug'                 => !empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['name']),
            'tagline'              => $validated['tagline'] ?? null,
            'short_description'    => $validated['short_description'] ?? null,
            'description'          => $validated['description'] ?? null,
            'ingredients'          => $validated['ingredients'] ?? null,
            'spice_level'          => $validated['spice_level'] ?? null,
            'shelf_life'           => $validated['shelf_life'] ?? '12 Months',
            'storage_instructions' => $validated['storage_instructions'] ?? 'Store in a cool, dry place. Keep airtight.',
            'image'                => $imagePath,
            'is_featured'          => $request->boolean('is_featured'),
            'is_bestseller'        => $request->boolean('is_bestseller'),
            'is_active'            => $request->boolean('is_active', true),
        ];
    }

    private function variantAttributes(array $variant, bool $isDefault): array
    {
        return [
            'weight_value'   => $variant['weight_value'],
            'sku'            => $variant['sku'] ?? 'SKU-' . strtoupper(Str::random(6)),
            'price'          => $variant['price'],
            'sale_price'     => !empty($variant['sale_price']) ? $variant['sale_price'] : null,
            'stock_quantity' => $variant['stock_quantity'],
            'is_default'     => $isDefault,
        ];
    }
}
