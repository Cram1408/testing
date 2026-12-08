<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\ImageUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        // BUG-062: array filter/search input is a clean 422.
        $validated = $request->validate([
            'q'        => 'nullable|string|max:100',
            'category' => 'nullable|integer',
        ]);

        $categories = Category::orderBy('name')->get();
        $query = Product::with(['category', 'variants']);

        if (! empty($validated['category'])) {
            $query->where('category_id', $validated['category']);
        }

        if (! empty($validated['q'])) {
            $search = addcslashes($validated['q'], '%_\\');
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

        try {
            DB::transaction(function () use ($validated, $imagePath, $request) {
                $product = Product::create($this->productAttributes($validated, $request, $imagePath));

                $defaultSet = false;
                foreach ($validated['variants'] as $idx => $v) {
                    $isDef = ! empty($v['is_default']) || (! $defaultSet && $idx === 0);
                    if ($isDef) {
                        $defaultSet = true;
                    }

                    $product->variants()->create($this->variantAttributes($v, $isDef));
                }
            });
        } catch (Throwable $e) {
            // BUG-053: do not orphan the just-uploaded file.
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }
            throw $e;
        }

        return redirect()->route('admin.products.index')->with('success', 'Product and variants created successfully.');
    }

    public function edit($product)
    {
        // BUG-072: resolved after authorisation middleware.
        $product = Product::findOrFail($product);
        $categories = Category::orderBy('name')->get();
        $product->load('variants');
        return view('admin.products.edit', compact('product', 'categories'));
    }

    public function update(Request $request, $product)
    {
        $product = Product::findOrFail($product);
        $validated = $this->validateProduct($request, $product);

        $oldImagePath = $product->image;
        $newImagePath = $request->hasFile('image') ? $request->file('image')->store('products', 'public') : null;
        $imagePath = $newImagePath ?? $oldImagePath;

        try {
            DB::transaction(function () use ($validated, $imagePath, $product, $request) {
                // Lock the product row so variant replacement cannot
                // interleave with another admin edit.
                Product::whereKey($product->id)->lockForUpdate()->first();

                $product->update($this->productAttributes($validated, $request, $imagePath));

                $existingVariantIds = [];
                foreach ($validated['variants'] as $v) {
                    $attrs = $this->variantAttributes($v, ! empty($v['is_default']));

                    if (! empty($v['id'])) {
                        $existingVariantIds[] = (int) $v['id'];
                        ProductVariant::where('id', $v['id'])->where('product_id', $product->id)->update($attrs);
                    } else {
                        $existingVariantIds[] = $product->variants()->create($attrs)->id;
                    }
                }

                $product->variants()->whereNotIn('id', $existingVariantIds)->delete();
            });
        } catch (Throwable $e) {
            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }
            throw $e;
        }

        // BUG-053: delete the replaced upload only after the update
        // succeeded, and only if nothing else references it.
        if ($newImagePath && $oldImagePath !== $newImagePath) {
            ImageUrl::deleteUploadedIfUnreferenced($oldImagePath);
        }

        return redirect()->route('admin.products.index')->with('success', 'Product and variants updated successfully.');
    }

    public function destroy($product)
    {
        $product = Product::findOrFail($product);
        $imagePath = $product->image;
        $product->delete();
        ImageUrl::deleteUploadedIfUnreferenced($imagePath);

        return redirect()->route('admin.products.index')->with('success', 'Product deleted successfully.');
    }

    private function validateProduct(Request $request, ?Product $product = null): array
    {
        $validated = $request->validate([
            'category_id'               => 'required|integer|exists:categories,id',
            'name'                      => 'required|string|max:150',
            'slug'                      => 'nullable|string|max:150',
            'tagline'                   => 'nullable|string|max:200',
            'short_description'         => 'nullable|string|max:5000',
            'description'               => 'nullable|string|max:10000',
            'ingredients'               => 'nullable|string|max:5000',
            'spice_level'               => 'nullable|string|max:50',
            'shelf_life'                => 'nullable|string|max:50',
            'storage_instructions'      => 'nullable|string|max:150',
            'image'                     => 'nullable|image|max:2048',
            'is_featured'               => 'nullable|boolean',
            'is_bestseller'             => 'nullable|boolean',
            'is_active'                 => 'nullable|boolean',
            'variants'                  => 'required|array|min:1|max:50',
            'variants.*.id'             => 'nullable|integer',
            'variants.*.weight_value'   => 'required|string|max:50',
            'variants.*.sku'            => 'nullable|string|max:50',
            'variants.*.price'          => 'required|numeric|gt:0|max:1000000',
            'variants.*.sale_price'     => 'nullable|numeric|min:0|max:1000000',
            'variants.*.stock_quantity' => 'required|integer|min:0|max:1000000',
            'variants.*.is_default'     => 'nullable|boolean',
        ]);

        // BUG-062: the slug actually stored is the normalised one, so
        // uniqueness is checked on that value (a raw-value check let
        // "Mango Pickle!" collide with "mango-pickle" as a DB 500).
        $slug = Str::slug(! empty($validated['slug']) ? $validated['slug'] : $validated['name']);
        if ($slug === '') {
            throw ValidationException::withMessages(['slug' => 'A valid slug could not be generated from the name.']);
        }
        $slugTaken = Product::where('slug', $slug)
            ->when($product, fn ($q) => $q->where('id', '!=', $product->id))
            ->exists();
        if ($slugTaken) {
            throw ValidationException::withMessages(['slug' => 'This slug is already used by another product.']);
        }
        $validated['slug'] = $slug;

        $variantIds = [];
        $skus = [];
        foreach ($validated['variants'] as $i => $v) {
            if (! empty($v['sale_price']) && (float) $v['sale_price'] > (float) $v['price']) {
                throw ValidationException::withMessages([
                    "variants.{$i}.sale_price" => 'Sale price cannot be higher than the regular price.',
                ]);
            }

            if (! empty($v['id'])) {
                $variantId = (int) $v['id'];
                if (in_array($variantId, $variantIds, true)) {
                    throw ValidationException::withMessages([
                        "variants.{$i}.id" => 'The same variant was submitted more than once.',
                    ]);
                }
                $variantIds[] = $variantId;

                // BUG-062: a variant id belonging to another product
                // must never be accepted (it previously deleted this
                // product's own variants and left it variant-less).
                $belongs = $product && $product->variants()->whereKey($variantId)->exists();
                if (! $belongs) {
                    throw ValidationException::withMessages([
                        "variants.{$i}.id" => 'This variant does not belong to this product.',
                    ]);
                }
            }

            $sku = isset($v['sku']) ? trim((string) $v['sku']) : '';
            if ($sku !== '') {
                $key = strtoupper($sku);
                if (isset($skus[$key])) {
                    throw ValidationException::withMessages([
                        "variants.{$i}.sku" => 'This SKU is duplicated in the submitted variants.',
                    ]);
                }
                $skus[$key] = true;

                $skuTaken = ProductVariant::whereRaw('UPPER(sku) = ?', [$key])
                    ->when(! empty($v['id']), fn ($q) => $q->where('id', '!=', (int) $v['id']))
                    ->exists();
                if ($skuTaken) {
                    throw ValidationException::withMessages([
                        "variants.{$i}.sku" => 'This SKU is already used by another variant.',
                    ]);
                }
            }
        }

        return $validated;
    }

    private function productAttributes(array $validated, Request $request, ?string $imagePath): array
    {
        return [
            'category_id'          => $validated['category_id'],
            'name'                 => $validated['name'],
            'slug'                 => $validated['slug'],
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
        $sku = isset($variant['sku']) ? trim((string) $variant['sku']) : '';

        return [
            'weight_value'   => $variant['weight_value'],
            'sku'            => $sku !== '' ? $sku : 'SKU-' . strtoupper(Str::random(6)),
            'price'          => $variant['price'],
            'sale_price'     => ! empty($variant['sale_price']) ? $variant['sale_price'] : null,
            'stock_quantity' => $variant['stock_quantity'],
            'is_default'     => $isDefault,
        ];
    }
}
