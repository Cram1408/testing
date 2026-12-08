<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        // BUG-062: array filter/search input is a clean 422.
        $validated = $request->validate([
            'q'       => 'nullable|string|max:100',
            'status'  => 'nullable|in:all,pending,processing,shipped,delivered,cancelled,returned',
            'payment' => 'nullable|in:all,pending,paid,failed,refunded',
        ]);

        $query = Order::with('items');

        if (! empty($validated['status']) && $validated['status'] !== 'all') {
            $query->where('order_status', $validated['status']);
        }

        if (! empty($validated['payment']) && $validated['payment'] !== 'all') {
            $query->where('payment_status', $validated['payment']);
        }

        if (! empty($validated['q'])) {
            $search = addcslashes($validated['q'], '%_\\');
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_email', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        $orders = $query->latest()->paginate(12)->withQueryString();

        $statusCounts = [
            'all' => Order::count(),
            'pending' => Order::where('order_status', 'pending')->count(),
            'processing' => Order::where('order_status', 'processing')->count(),
            'shipped' => Order::where('order_status', 'shipped')->count(),
            'delivered' => Order::where('order_status', 'delivered')->count(),
            'cancelled' => Order::where('order_status', 'cancelled')->count(),
            'returned' => Order::where('order_status', 'returned')->count(),
        ];

        return view('admin.orders.index', compact('orders', 'statusCounts'));
    }

    public function show($order)
    {
        // BUG-072: resolved after authorisation middleware.
        $order = Order::findOrFail($order);
        $order->load(['items.product', 'items.variant', 'user']);
        return view('admin.orders.show', compact('order'));
    }

    public function update(Request $request, $order)
    {
        $order = Order::findOrFail($order);

        $validated = $request->validate([
            'order_status'    => 'required|in:pending,processing,shipped,delivered,cancelled,returned',
            'payment_status'  => 'required|in:pending,paid,failed,refunded',
            'tracking_number' => 'nullable|string|max:100',
            'courier_name'    => 'nullable|string|max:100',
            'notes'           => 'nullable|string|max:1000',
            'payment_override_reason' => 'nullable|string|max:500',
            'restock_items'   => 'nullable|boolean',
        ]);

        // BUG-024: enforce status transition maps (same-status = no-op edit, allowed).
        $orderTransitions = [
            'pending'    => ['pending', 'processing', 'cancelled'],
            'processing' => ['processing', 'shipped', 'cancelled'],
            'shipped'    => ['shipped', 'delivered', 'returned'],
            'delivered'  => ['delivered', 'returned'],
            'cancelled'  => ['cancelled'],
            'returned'   => ['returned'],
        ];
        $paymentTransitions = [
            'pending'  => ['pending', 'paid', 'failed'],
            'failed'   => ['failed', 'pending', 'paid'],
            'paid'     => ['paid', 'refunded'],
            'refunded' => ['refunded'],
        ];
        if (! in_array($validated['order_status'], $orderTransitions[$order->order_status] ?? [], true)) {
            throw ValidationException::withMessages([
                'order_status' => "Order cannot move from {$order->order_status} to {$validated['order_status']}.",
            ]);
        }
        if (! in_array($validated['payment_status'], $paymentTransitions[$order->payment_status] ?? [], true)) {
            throw ValidationException::withMessages([
                'payment_status' => "Payment cannot move from {$order->payment_status} to {$validated['payment_status']}.",
            ]);
        }
        if ($validated['payment_status'] === 'paid' && $order->payment_status !== 'paid'
            && in_array($validated['order_status'], ['cancelled', 'returned'], true)) {
            throw ValidationException::withMessages([
                'payment_status' => 'A cancelled/returned order cannot be marked paid.',
            ]);
        }

        // BUG-024 (partial): manually claiming money moved needs
        // authority and a recorded reason. Online orders are normally
        // marked paid only by gateway verification; COD cash
        // collection/refund is a legitimate manual workflow.
        $overrideReason = trim((string) ($validated['payment_override_reason'] ?? ''));
        unset($validated['payment_override_reason'], $validated['restock_items']);
        $paymentChanging = $validated['payment_status'] !== $order->payment_status;
        $isOverride = false;

        if ($paymentChanging && $validated['payment_status'] === 'paid' && $order->payment_method !== 'cod') {
            if (! auth()->user()->isSuperAdmin() || $overrideReason === '') {
                throw ValidationException::withMessages([
                    'payment_status' => 'An online order can only be marked paid by gateway verification, or by a Super Admin recording an override reason.',
                ]);
            }
            $isOverride = true;
        }

        if ($paymentChanging && $validated['payment_status'] === 'refunded') {
            if ($overrideReason === '' || ($order->payment_method !== 'cod' && ! auth()->user()->isSuperAdmin())) {
                throw ValidationException::withMessages([
                    'payment_status' => 'Marking an order refunded requires a recorded reason' . ($order->payment_method !== 'cod' ? ' and Super Admin authority for online payments.' : '.'),
                ]);
            }
            $isOverride = true;
        }

        if ($isOverride) {
            // Append to notes rather than replacing the customer's note.
            $baseNotes = trim((string) ($validated['notes'] ?? $order->notes ?? ''));
            $validated['notes'] = trim($baseNotes . "\n[payment override by admin #" . auth()->id() . ": {$overrideReason}]");
        }

        $previousStatus = $order->order_status;
        $previousPaymentStatus = $order->payment_status;
        $restock = $request->boolean('restock_items');

        // Read-check-write under lock so the gate and the one-time
        // restock cannot be raced by a second admin request.
        DB::transaction(function () use ($order, $validated, $previousStatus, $restock) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->order_status !== $previousStatus) {
                throw ValidationException::withMessages([
                    'order_status' => 'This order was just updated by someone else. Reload and try again.',
                ]);
            }

            $locked->update($validated);
            $order->refresh();

            if ($restock && in_array($validated['order_status'], ['cancelled', 'returned'], true)
                && ! in_array($previousStatus, ['cancelled', 'returned'], true)) {
                foreach ($locked->items as $item) {
                    if ($item->variant) {
                        $item->variant->increment('stock_quantity', $item->quantity);
                    }
                }
            }
        });

        // BUG-024: audit trail (no customer PII).
        Log::info('[admin-order-update]', [
            'admin_id' => auth()->id(),
            'order_number' => $order->order_number,
            'order_status' => [$previousStatus, $validated['order_status']],
            'payment_status' => [$previousPaymentStatus, $validated['payment_status']],
            'payment_override_reason' => $isOverride ? $overrideReason : null,
            'restock_items' => $restock,
        ]);

        return back()->with('success', "Order #{$order->order_number} status updated successfully.");
    }

    public function invoice($order)
    {
        $order = Order::findOrFail($order);
        $order->load(['items.product', 'items.variant', 'user']);
        return view('orders.invoice', compact('order'));
    }
}
