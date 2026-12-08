<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $query = Order::with('items');

        if ($request->filled('status') && $request->get('status') !== 'all') {
            $query->where('order_status', $request->get('status'));
        }

        if ($request->filled('payment') && $request->get('payment') !== 'all') {
            $query->where('payment_status', $request->get('payment'));
        }

        if ($request->filled('q')) {
            $search = $request->get('q');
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

    public function show(Order $order)
    {
        $order->load(['items.product', 'items.variant', 'user']);
        return view('admin.orders.show', compact('order'));
    }

    public function update(Request $request, Order $order)
    {
        $validated = $request->validate([
            'order_status'    => 'required|in:pending,processing,shipped,delivered,cancelled,returned',
            'payment_status'  => 'required|in:pending,paid,failed,refunded',
            'tracking_number' => 'nullable|string|max:100',
            'courier_name'    => 'nullable|string|max:100',
            'notes'           => 'nullable|string|max:1000',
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

        // If order status is being transitioned to cancelled/returned and restock requested
        $previousStatus = $order->order_status;
        $previousPaymentStatus = $order->payment_status;
        $order->update($validated);

        // BUG-024: audit trail (no customer PII).
        Log::info('[admin-order-update]', [
            'admin_id' => auth()->id(),
            'order_number' => $order->order_number,
            'order_status' => [$previousStatus, $validated['order_status']],
            'payment_status' => [$previousPaymentStatus, $validated['payment_status']],
            'restock_items' => $request->boolean('restock_items'),
        ]);

        if ($request->boolean('restock_items') && in_array($validated['order_status'], ['cancelled', 'returned']) && !in_array($previousStatus, ['cancelled', 'returned'])) {
            foreach ($order->items as $item) {
                if ($item->variant) {
                    $item->variant->increment('stock_quantity', $item->quantity);
                }
            }
        }

        return back()->with('success', "Order #{$order->order_number} status updated successfully.");
    }

    public function invoice(Order $order)
    {
        $order->load(['items.product', 'items.variant', 'user']);
        return view('orders.invoice', compact('order'));
    }
}
