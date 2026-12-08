<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * BUG-033/034/043: one place for order expiry, customer cancellation
 * and stock release, always under a row lock with a one-time
 * stock_released_at flag so restock happens exactly once no matter
 * which path (customer cancel, expiry sweep, admin restock) runs.
 */
class OrderLifecycleService
{
    /**
     * Cancel an order and release its stock, if its current state
     * still allows cancellation. Returns true when this call did the
     * cancelling, false when the order was already in a state that
     * must not be cancelled (paid/shipped/delivered/cancelled/...).
     */
    public function cancelWithRestock(Order $order, string $reason): bool
    {
        return DB::transaction(function () use ($order, $reason) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isCancellable()) {
                return false;
            }

            $this->releaseStockLocked($locked);

            $locked->update([
                'order_status' => 'cancelled',
                'payment_status' => $locked->payment_status === 'paid' ? 'paid' : 'failed',
                'expires_at' => null,
            ]);

            Log::info('[order-cancelled]', [
                'order_number' => $locked->order_number,
                'reason' => $reason,
            ]);

            $order->refresh();

            return true;
        });
    }

    /**
     * Expire one order if its reservation window has passed.
     * Online orders expire while unpaid; COD orders expire only while
     * still pending (an admin moving one to processing keeps it).
     */
    public function expireIfDue(Order $order): bool
    {
        if (! $order->expires_at || $order->expires_at->isFuture()) {
            return false;
        }

        if ($order->payment_status === 'paid'
            || ! in_array($order->order_status, ['pending'], true)) {
            return false;
        }

        return $this->cancelWithRestock($order, 'expired-unpaid');
    }

    /** Sweep all due orders; returns how many were expired. */
    public function expireDueOrders(int $limit = 200): int
    {
        $due = Order::whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('order_status', 'pending')
            ->where('payment_status', '!=', 'paid')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $expired = 0;
        foreach ($due as $order) {
            if ($this->expireIfDue($order)) {
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * Restock exactly once. Caller must already hold the order row
     * lock inside a transaction. Variants are locked in id order to
     * keep lock ordering consistent with checkout (BUG-059).
     */
    public function releaseStockLocked(Order $lockedOrder): void
    {
        if ($lockedOrder->stock_released_at !== null) {
            return;
        }

        $items = $lockedOrder->items()->orderBy('product_variant_id')->get();
        $variantIds = $items->pluck('product_variant_id')->filter()->unique()->sort()->values();

        $variants = ProductVariant::whereIn('id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $variant = $variants->get($item->product_variant_id);
            if ($variant) {
                $variant->increment('stock_quantity', $item->quantity);
            }
        }

        $lockedOrder->forceFill(['stock_released_at' => now()])->save();
    }
}
