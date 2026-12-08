<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\SettingService;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index()
    {
        // BUG-048/049: only active categories, counts of shop-visible
        // products, and no inactive-category / variant-less products.
        $categories = Category::active()
            ->withCount(['products' => fn ($q) => $q->active()->has('variants')])
            ->orderBy('sort_order')
            ->get();
        $featuredProducts = Product::storefrontVisible()->featured()->with(['category', 'variants'])->take(6)->get();
        $bestsellers = Product::storefrontVisible()->bestseller()->with(['category', 'variants'])->take(8)->get();
        $recentProducts = Product::storefrontVisible()->with(['category', 'variants'])->latest()->take(4)->get();
        // BUG-061: copy follows the configured threshold, not hard-coded ₹499.
        $freeShippingMin = (float) SettingService::get('free_shipping_min', 499);

        return view('home', compact('categories', 'featuredProducts', 'bestsellers', 'recentProducts', 'freeShippingMin'));
    }
}
