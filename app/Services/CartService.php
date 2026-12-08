<?php

namespace App\Services;

use App\Models\ProductVariant;

class CartService
{
    const FREE_SHIPPING_THRESHOLD = 499;
    const STANDARD_SHIPPING_FEE = 49;

    /**
     * Get all items currently in cart with live variant & product info
     */
    public function getItems(): array
    {
        $rawCart = session()->get('cart', []);
        $items = [];

        $pruned = false;
        foreach ($rawCart as $variantId => $item) {
            $variant = ProductVariant::with('product.category')->find($variantId);
            // BUG-022: drop zero-stock (or inactive/missing) items instead of clamping to qty 1.
            if (! $variant || ! $variant->product || ! $variant->product->is_active || ! $variant->product->category || ! $variant->product->category->is_active || $variant->stock_quantity <= 0) { // BUG-048 residual: inactive category too
                unset($rawCart[$variantId]);
                $pruned = true;
                continue;
            }
            $qty = min($item['quantity'], $variant->stock_quantity);
            $price = (float) $variant->effective_price;
            $items[$variantId] = [
                'variant_id' => $variant->id,
                'product_id' => $variant->product->id,
                'name' => $variant->product->name,
                'slug' => $variant->product->slug,
                'weight' => $variant->weight_value,
                'price' => $price,
                'original_price' => (float) $variant->price,
                'image' => $variant->product->image,
                'image_url' => \App\Support\ImageUrl::resolve($variant->product->image),
                'quantity' => $qty,
                'max_stock' => $variant->stock_quantity,
                'total' => $price * $qty,
            ];
        }
        if ($pruned) {
            session()->put('cart', $rawCart);
        }

        return $items;
    }

    /**
     * Add item to cart
     */
    public function add(int $variantId, int $quantity = 1): array
    {
        $variant = ProductVariant::with('product.category')->findOrFail($variantId);

        if (! $variant->product || ! $variant->product->is_active
            || ! $variant->product->category || ! $variant->product->category->is_active) {
            return ['success' => false, 'message' => 'Sorry, this item is not available.'];
        }

        if ($variant->stock_quantity <= 0) {
            return ['success' => false, 'message' => 'Sorry, this item is currently out of stock.'];
        }

        $cart = session()->get('cart', []);

        $currentQty = isset($cart[$variantId]) ? $cart[$variantId]['quantity'] : 0;
        $newQty = min($currentQty + $quantity, $variant->stock_quantity);

        $cart[$variantId] = [
            'variant_id' => $variant->id,
            'quantity' => $newQty,
        ];

        session()->put('cart', $cart);

        return [
            'success' => true,
            'message' => "{$variant->product->name} ({$variant->weight_value}) added to cart!",
            'count' => $this->getCount(),
            'subtotal' => $this->getSubtotal(),
        ];
    }

    /**
     * Update item quantity
     */
    public function update(int $variantId, int $quantity): array
    {
        $cart = session()->get('cart', []);

        if (!isset($cart[$variantId])) {
            return ['success' => false, 'message' => 'Item not found in cart.'];
        }

        if ($quantity <= 0) {
            return $this->remove($variantId);
        }

        $variant = ProductVariant::with('product.category')->find($variantId);
        if (!$variant || ! $variant->product || ! $variant->product->is_active
            || ! $variant->product->category || ! $variant->product->category->is_active) {
            unset($cart[$variantId]);
            session()->put('cart', $cart);
            return ['success' => false, 'message' => 'This item is not available.'];
        }

        $allowedQty = min($quantity, $variant->stock_quantity);
        $cart[$variantId]['quantity'] = $allowedQty;
        session()->put('cart', $cart);

        return [
            'success' => true,
            'message' => 'Cart updated.',
            'count' => $this->getCount(),
            'subtotal' => $this->getSubtotal(),
        ];
    }

    /**
     * Remove item from cart
     */
    public function remove(int $variantId): array
    {
        $cart = session()->get('cart', []);
        if (isset($cart[$variantId])) {
            unset($cart[$variantId]);
            session()->put('cart', $cart);
        }

        return [
            'success' => true,
            'message' => 'Item removed from cart.',
            'count' => $this->getCount(),
            'subtotal' => $this->getSubtotal(),
        ];
    }

    /**
     * Clear all cart items
     */
    public function clear(): void
    {
        session()->forget('cart');
    }

    /**
     * Get subtotal of cart items
     */
    public function getSubtotal(): float
    {
        $items = $this->getItems();
        $subtotal = 0;
        foreach ($items as $item) {
            $subtotal += $item['total'];
        }
        return round($subtotal, 2);
    }

    /**
     * Get shipping fee
     */
    public function getShippingFee(): float
    {
        $subtotal = $this->getSubtotal();
        $freeThreshold = (float) SettingService::get('free_shipping_min', self::FREE_SHIPPING_THRESHOLD);
        $standardFee = (float) SettingService::get('standard_shipping_fee', self::STANDARD_SHIPPING_FEE);

        if ($subtotal <= 0 || $freeThreshold <= 0 || $subtotal >= $freeThreshold) {
            return 0.00;
        }
        return $standardFee;
    }

    /**
     * Get grand total
     */
    /** BUG-061: admin-configured packaging charge, actually applied. */
    public function getPackagingFee(): float
    {
        if ($this->getSubtotal() <= 0) {
            return 0.0;
        }

        return round(max(0, (float) SettingService::get('packaging_charge', 0)), 2);
    }

    public function getTotal(): float
    {
        return round($this->getSubtotal() + $this->getShippingFee() + $this->getPackagingFee(), 2);
    }

    /**
     * Get total quantity count
     */
    public function getCount(): int
    {
        $items = $this->getItems();
        $count = 0;
        foreach ($items as $item) {
            $count += $item['quantity'];
        }
        return $count;
    }

    /**
     * Amount remaining for free shipping
     */
    /** Admin-configured free-shipping threshold (BUG-021). */
    public function getFreeShippingThreshold(): float
    {
        return (float) SettingService::get('free_shipping_min', self::FREE_SHIPPING_THRESHOLD);
    }

    public function getFreeShippingRemaining(): float
    {
        $subtotal = $this->getSubtotal();
        return max(0, round($this->getFreeShippingThreshold() - $subtotal, 2));
    }
}
