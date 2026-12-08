<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use RuntimeException;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        // BUG-062: array search input must be a clean 422, not a 500.
        $validated = $request->validate([
            'q' => 'nullable|string|max:100',
        ]);

        $query = User::where('role', 'customer')->withCount('orders')->withSum('orders', 'total_amount');

        if (! empty($validated['q'])) {
            $search = addcslashes($validated['q'], '%_\\');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('city', 'like', "%{$search}%");
            });
        }

        $customers = $query->latest()->paginate(12)->withQueryString();

        return view('admin.customers.index', compact('customers'));
    }

    public function show($customer)
    {
        // BUG-035/072: resolved after authorisation middleware, and
        // only customer accounts are reachable here — an admin or
        // Super Admin id is a plain 404, never manageable as a
        // "customer".
        $customer = User::where('role', 'customer')->findOrFail($customer);

        $orders = $customer->orders()->with('items.product')->latest()->paginate(8);
        $totalSpent = $customer->orders()->where('payment_status', 'paid')->sum('total_amount');
        $isDeactivated = $customer->is_deactivated;

        return view('admin.customers.show', compact('customer', 'orders', 'totalSpent', 'isDeactivated'));
    }

    public function toggleStatus($customer)
    {
        $customer = User::where('role', 'customer')->findOrFail($customer);

        try {
            if ($customer->is_deactivated) {
                \App\Services\AdminRoleService::activate($customer->id);
                $msg = "Customer {$customer->name} has been reactivated.";
            } else {
                \App\Services\AdminRoleService::deactivate($customer->id, 'Deactivated by administrator.');
                $msg = "Customer {$customer->name} has been deactivated.";
            }
        } catch (RuntimeException $e) {
            // BUG-052: corrupt deactivation state fails closed.
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $msg);
    }
}
