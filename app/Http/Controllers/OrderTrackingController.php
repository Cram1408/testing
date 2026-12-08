<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Support\OrderAccess;
use Illuminate\Http\Request;

class OrderTrackingController extends Controller
{
    public function index(Request $request)
    {
        $order = null;
        $orderNumber = $request->query('order_number');

        if ($orderNumber) {
            $found = Order::where('order_number', trim($orderNumber))
                ->with(['items.product', 'items.variant'])
                ->first();

            // BUG-010: GET with only an order number must not bypass the
            // contact check. Only a session that placed/verified the
            // order, its authenticated owner, or a signed link sees it;
            // everyone else gets the same empty form as a bad number.
            if ($found && OrderAccess::canView($request, $found, 'tracking')) {
                $order = $found;
            }
        }

        return view('orders.track', compact('order', 'orderNumber'));
    }

    public function track(Request $request)
    {
        $request->validate([
            'order_number' => 'required|string|max:50',
            'contact' => 'required|string|max:100',
        ]);

        $orderNumber = trim($request->order_number);
        $contact = trim($request->contact);

        $order = Order::where('order_number', $orderNumber)
            ->where(function ($q) use ($contact) {
                $q->where('customer_email', $contact)
                  ->orWhere('customer_phone', $contact);
            })
            ->with(['items.product', 'items.variant'])
            ->first();

        if (!$order) {
            return back()->withInput()->with('error', 'No order found matching order number and contact details provided. Please verify and try again.');
        }

        // BUG-039: contact verification grants TRACKING scope only,
        // for 30 minutes — it must not open the full-PII invoice or
        // confirmation pages.
        OrderAccess::grant($request, $order->order_number,
            scopes: ['tracking'],
            expiresAt: now()->addMinutes(30));

        return view('orders.track', compact('order', 'orderNumber'));
    }
}
