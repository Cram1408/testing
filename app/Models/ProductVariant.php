<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductVariant extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'weight_value',
        'sku',
        'price',
        'sale_price',
        'stock_quantity',
        'is_default',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'stock_quantity' => 'integer',
        'is_default' => 'boolean',
    ];

    protected static function booted(): void
    {
        // BUG-049: keep at most one default variant per product and
        // normalise blank SKUs to null (so the unique index allows
        // several SKU-less variants). Bulk query updates bypass model
        // events; admin validation remains the first line of defence.
        static::saving(function (ProductVariant $variant) {
            if (is_string($variant->sku)) {
                $variant->sku = trim($variant->sku) ?: null;
            }
        });
        static::saved(function (ProductVariant $variant) {
            if ($variant->is_default) {
                static::where('product_id', $variant->product_id)
                    ->where('id', '!=', $variant->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function getEffectivePriceAttribute()
    {
        return ($this->sale_price && $this->sale_price < $this->price)
            ? $this->sale_price
            : $this->price;
    }

    public function getDiscountPercentAttribute()
    {
        if ($this->sale_price && $this->sale_price < $this->price && $this->price > 0) {
            return round((($this->price - $this->sale_price) / $this->price) * 100);
        }
        return 0;
    }

    public function isInStock(): bool
    {
        return $this->stock_quantity > 0;
    }
}
