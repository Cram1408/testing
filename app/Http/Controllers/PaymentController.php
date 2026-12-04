<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CartService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService,
        protected CartService $cartService
    ) {}

    public function show(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->with(['items.product', 'items.variant'])
            ->firstOrFail();

        if ($order->payment_status === 'paid' || $order->payment_method === 'cod') {
            return redirect()->route('checkout.confirmation', $order->order_number);
        }

        try {
            $gateway = $this->paymentService->createGatewayOrder($order);
        } catch (\Throwable $e) {
            return redirect()->route('checkout.index')->with('error', $e->getMessage());
        }

        return view('payment.checkout', compact('order', 'gateway'));
    }

    public function verify(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        if ($order->payment_status === 'paid') {
            $this->cartService->clear();
            return redirect()->route('checkout.confirmation', $order->order_number);
        }

        if ($this->paymentService->isLiveConfigured()) {
            $validated = $request->validate([
                'razorpay_order_id'   => 'required|string',
                'razorpay_payment_id' => 'required|string',
                'razorpay_signature'  => 'required|string',
            ]);

            $isValid = $this->paymentService->verifyRazorpaySignature(
                $validated['razorpay_order_id'],
                $validated['razorpay_payment_id'],
                $validated['razorpay_signature']
            );

            if (!$isValid) {
                $order->update(['payment_status' => 'failed']);
                return redirect()->route('payment.checkout', $order->order_number)
                    ->with('error', 'Payment signature verification failed. Please try again.');
            }

            $paymentRef = $validated['razorpay_payment_id'];
        } else {
            $validated = $request->validate([
                'gateway_order_id' => 'required|string',
                'sandbox_token'    => 'required|string',
            ]);

            $isValid = $this->paymentService->verifySandboxToken(
                $order->order_number,
                $validated['gateway_order_id'],
                $validated['sandbox_token']
            );

            if (!$isValid) {
                $order->update(['payment_status' => 'failed']);
                return redirect()->route('payment.checkout', $order->order_number)
                    ->with('error', 'Invalid payment verification token. Please retry.');
            }

            $paymentRef = 'PAY_SBX_' . strtoupper(Str::random(10));
        }

        $notePrefix = $order->notes ? $order->notes . "\n" : '';
        $order->update([
            'payment_status' => 'paid',
            'order_status'   => 'processing',
            'notes'          => $notePrefix . "Payment Ref: {$paymentRef}",
        ]);

        $this->cartService->clear();

        return redirect()->route('checkout.confirmation', $order->order_number)
            ->with('success', "Payment successful! Reference: {$paymentRef}");
    }

    public function failed(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        if ($order->payment_status !== 'paid') {
            $order->update(['payment_status' => 'failed']);
        }

        return redirect()->route('payment.checkout', $order->order_number)
            ->with('error', $request->input('reason', 'Payment was not completed. You can retry or switch to Cash on Delivery.'));
    }

    public function switchToCod(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        if ($order->payment_status === 'paid') {
            return redirect()->route('checkout.confirmation', $order->order_number);
        }

        $order->update([
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);

        $this->cartService->clear();

        return redirect()->route('checkout.confirmation', $order->order_number)
            ->with('success', 'Switched to Cash on Delivery. Your order has been placed!');
    }

    public function cancel(string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with('items.variant')->firstOrFail();

        if ($order->payment_status === 'paid') {
            return redirect()->route('checkout.confirmation', $order->order_number);
        }

        DB::transaction(function () use ($order) {
            if ($order->order_status !== 'cancelled') {
                foreach ($order->items as $item) {
                    if ($item->variant) {
                        $item->variant->increment('stock_quantity', $item->quantity);
                    }
                }
                $order->update([
                    'order_status'   => 'cancelled',
                    'payment_status' => 'failed',
                ]);
            }
        });

        return redirect()->route('cart.index')
            ->with('info', 'Payment cancelled and items remain in your cart.');
    }
}

