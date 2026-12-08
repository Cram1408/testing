<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Support\OtpSessionProof;
use App\Support\PhoneNumber;
use App\Support\ValidationRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class CustomerAccountController extends Controller
{
    public function dashboard()
    {
        return redirect()->route('customer.profile');
    }

    public function profile()
    {
        $user = Auth::user();
        // BUG-023: match by user_id only; guest orders with an unverified email are not owned.
        $ordersCount = Order::where('user_id', $user->id)->count();

        return view('customer.profile', compact('user', 'ordersCount'));
    }

    public function orders()
    {
        $user = Auth::user();
        $orders = Order::where('user_id', $user->id) // BUG-023
            ->with(['items.product', 'items.variant'])
            ->latest()
            ->paginate(10);

        $ordersCount = $orders->total();

        return view('customer.orders', compact('user', 'orders', 'ordersCount'));
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        // BUG-051: canonical phone before validation/uniqueness checks.
        if ($request->has('phone')) {
            $request->merge(['phone' => PhoneNumber::normalize((string) $request->input('phone'))]);
        }

        $validated = $request->validate(
            array_merge(
                ValidationRules::name(),
                ValidationRules::phone('phone', false, unique: true, ignoreId: $user->id), // BUG-018
                ['address' => 'nullable|string|max:255'],
                ValidationRules::addressFields(false),
                ValidationRules::avatar(),
                ['remove_avatar' => 'nullable|boolean']
            ),
            ValidationRules::commonMessages()
        );

        // BUG-051: the phone is the OTP-reset identity, so changing it
        // requires OTP proof for the NEW number (single-use, expiring).
        $newPhone = $validated['phone'] ?? null;
        if ($newPhone !== null && $newPhone !== PhoneNumber::normalize($user->phone)) {
            if (! OtpSessionProof::consume($request->session(), 'phone_change', $newPhone)) {
                return back()->withInput()->withErrors([
                    'phone' => 'Please verify your new mobile number with OTP before changing it.',
                ]);
            }
        }

        if ($request->hasFile('avatar')) {
            $this->deleteStoredAvatar($user->avatar);
            $validated['avatar'] = $request->file('avatar')->store('avatars', 'public');
        } elseif ($request->boolean('remove_avatar')) {
            $this->deleteStoredAvatar($user->avatar);
            $validated['avatar'] = null;
        }

        unset($validated['remove_avatar']);
        $user->update($validated);

        return back()->with('success', 'Profile details updated successfully.');
    }

    public function orderDetail($orderNumber)
    {
        $order = $this->findCustomerOrder($orderNumber);

        return view('customer.order-detail', compact('order'));
    }

    public function invoice($orderNumber)
    {
        $order = $this->findCustomerOrder($orderNumber);

        return view('orders.invoice', compact('order'));
    }

    private function findCustomerOrder(string $orderNumber): Order
    {
        $user = Auth::user();

        return Order::where('order_number', $orderNumber)
            ->where('user_id', $user->id) // BUG-023
            ->with(['items.product', 'items.variant'])
            ->firstOrFail();
    }

    private function deleteStoredAvatar(?string $avatarPath): void
    {
        if ($avatarPath && Storage::disk('public')->exists($avatarPath)) {
            Storage::disk('public')->delete($avatarPath);
        }
    }
}
