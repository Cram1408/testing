<?php

namespace App\Support;

use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;

/**
 * BUG-053: image columns hold three kinds of value — seeded public
 * paths (images/...), external URLs, and admin uploads on the public
 * disk (products/..., categories/...). Views used asset() for all of
 * them, so uploads 404'd. This is the single resolver, and the single
 * place that decides whether a stored file may be deleted.
 */
class ImageUrl
{
    public static function resolve(?string $path, string $default = 'images/products/mango_pickle.png'): string
    {
        if (! $path) {
            return asset($default);
        }

        if (preg_match('#^(https?:)?//#', $path)) {
            return $path;
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'images/') || str_starts_with($path, 'storage/')) {
            return asset($path);
        }

        // Admin upload on the public disk: products/..., categories/...
        return Storage::disk('public')->url($path);
    }

    /**
     * Delete an uploaded image file if — and only if — it is an
     * admin upload no longer referenced anywhere. Seeded public
     * images (shared between records) and external URLs are never
     * touched, and a file still shown on a past order, product or
     * category is retained so historical thumbnails keep working.
     */
    public static function deleteUploadedIfUnreferenced(?string $path): void
    {
        if (! $path || ! preg_match('#^(products|categories)/#', $path)) {
            return;
        }

        $stillReferenced = Product::where('image', $path)->exists()
            || Category::where('image', $path)->exists()
            || OrderItem::where('image', $path)->exists();

        if (! $stillReferenced && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
