<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function index(Request $request)
    {
        // BUG-062: array filter/search input is a clean 422.
        $validated = $request->validate([
            'q'      => 'nullable|string|max:100',
            'filter' => 'nullable|in:low,out,all',
        ]);

        $query = ProductVariant::with(['product.category']);

        if (($validated['filter'] ?? null) === 'low') {
            $query->where('stock_quantity', '<=', 25)->where('stock_quantity', '>', 0);
        } elseif (($validated['filter'] ?? null) === 'out') {
            $query->where('stock_quantity', '<=', 0);
        }

        if (! empty($validated['q'])) {
            $search = addcslashes($validated['q'], '%_\\');
            $query->where(function ($q) use ($search) {
                $q->where('sku', 'like', "%{$search}%")
                  ->orWhere('weight_value', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($p) use ($search) {
                      $p->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $variants = $query->orderBy('stock_quantity', 'asc')->paginate(15)->withQueryString();

        $stats = [
            'total_items' => ProductVariant::count(),
            'low_stock' => ProductVariant::where('stock_quantity', '<=', 25)->where('stock_quantity', '>', 0)->count(),
            'out_of_stock' => ProductVariant::where('stock_quantity', '<=', 0)->count(),
        ];

        return view('admin.inventory.index', compact('variants', 'stats'));
    }

    public function update(Request $request, $variant)
    {
        // BUG-072: resolved after authorisation middleware.
        $variant = ProductVariant::findOrFail($variant);

        $validated = $request->validate([
            'stock_quantity' => 'required|integer|min:0|max:1000000',
        ]);

        $variant->update([
            'stock_quantity' => $validated['stock_quantity'],
        ]);

        return back()->with('success', "Stock updated for {$variant->product->name} ({$variant->weight_value}) to {$validated['stock_quantity']} units.");
    }
}
