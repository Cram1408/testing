<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CartService;
use App\Services\PaymentService;
use App\Support\OrderAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService,
        protected CartService $cartService
    ) {}

    public function show(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)
            ->with(['items.product', 'items.variant'])
            ->firstOrFail();

        // BUG-008: order number alone grants nothing.
        abort_unless(OrderAccess::canView($request, $order), 403);

        // Arriving via the signed payment link establishes the session
        // that the state-changing POST actions below require.
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number, actions: true);
        }

        if ($order->payment_status === 'paid' || $order->payment_method === 'cod') {
            return redirect(OrderAccess::confirmationUrl($order));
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

        abort_unless(OrderAccess::canAct($request, $order), 403);

        $live = $this->paymentService->isLiveConfigured();

        // BUG-006 fail closed: no live keys outside local/testing means
        // online payment is unavailable; leave the order unpaid for COD.
        if (! $live && ! $this->paymentService->isSandboxAllowed()) {
            return redirect(OrderAccess::paymentUrl($order))
                ->with('error', 'Online payment is not available right now. Please choose Cash on Delivery.');
        }

        $validated = $live
            ? $request->validate([
                'razorpay_order_id'   => 'required|string',
                'razorpay_payment_id' => 'required|string',
                'razorpay_signature'  => 'required|string',
            ])
            : $request->validate([
                'gateway_order_id' => 'required|string',
                'sandbox_token'    => 'required|string',
            ]);

        // BUG-011: verify + settle atomically under a row lock, bound to
        // the gateway order/amount stored for THIS order, with the
        // gateway payment id unique across orders (replay-proof).
        $result = DB::transaction(function () use ($order, $validated, $live) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $expectedPaise = (int) round($locked->total_amount * 100);

            if ($locked->payment_status === 'paid') {
                // Idempotent only for the very payment that settled it.
                $samePayment = $live
                    ? $locked->gateway_payment_id !== null
                        && hash_equals($locked->gateway_payment_id, $validated['razorpay_payment_id'])
                    : true;

                return $samePayment
                    ? ['ok' => true, 'ref' => $locked->gateway_payment_id]
                    : ['ok' => false, 'error' => 'This order has already been paid.'];
            }

            if ($live) {
                $gatewayOrderId = $validated['razorpay_order_id'];
                $paymentId = $validated['razorpay_payment_id'];

                if (! $locked->gateway_order_id
                    || ! hash_equals($locked->gateway_order_id, $gatewayOrderId)
                    || (int) $locked->gateway_amount !== $expectedPaise
                    || ($locked->gateway_currency ?? 'INR') !== 'INR') {
                    return ['ok' => false, 'error' => 'Payment does not match this order. Please retry from the payment page.'];
                }

                if (! $this->paymentService->verifyRazorpaySignature(
                    $gatewayOrderId,
                    $paymentId,
                    $validated['razorpay_signature']
                )) {
                    $locked->update(['payment_status' => 'failed']);
                    return ['ok' => false, 'error' => 'Payment signature verification failed. Please try again.'];
                }

                // Amount/currency/status confirmed with Razorpay itself;
                // fail closed if that check cannot be performed.
                $payment = $this->paymentService->fetchRazorpayPayment($paymentId);
                if ($payment === null
                    || ($payment['order_id'] ?? null) !== $gatewayOrderId
                    || (int) ($payment['amount'] ?? 0) !== $expectedPaise
                    || ($payment['currency'] ?? null) !== 'INR'
                    || ! in_array($payment['status'] ?? null, ['captured', 'authorized'], true)) {
                    return ['ok' => false, 'error' => 'Payment could not be confirmed with the gateway. Please contact support if money was debited.'];
                }

                $paymentRef = $paymentId;
            } else {
                // Sandbox (gated to local/testing by BUG-006 check above):
                // still bound to the gateway order stored for this order.
                if (! $locked->gateway_order_id
                    || ! hash_equals($locked->gateway_order_id, $validated['gateway_order_id'])
                    || (int) $locked->gateway_amount !== $expectedPaise
                    || ! $this->paymentService->verifySandboxToken(
                        $locked->order_number,
                        $validated['gateway_order_id'],
                        $validated['sandbox_token']
                    )) {
                    $locked->update(['payment_status' => 'failed']);
                    return ['ok' => false, 'error' => 'Invalid payment verification token. Please retry.'];
                }

                $paymentRef = 'PAY_SBX_' . strtoupper(Str::random(10));
            }

            // Replay: a gateway payment id may settle exactly one order
            // (also enforced by the unique index on gateway_payment_id).
            if (Order::where('gateway_payment_id', $paymentRef)
                ->whereKeyNot($locked->id)->exists()) {
                return ['ok' => false, 'error' => 'This payment has already been used for another order.'];
            }

            $notePrefix = $locked->notes ? $locked->notes . "\n" : '';
            $locked->update([
                'payment_status' => 'paid',
                'order_status'   => 'processing',
                'gateway_payment_id' => $paymentRef,
                'notes'          => $notePrefix . "Payment Ref: {$paymentRef}",
            ]);

            return ['ok' => true, 'ref' => $paymentRef];
        });

        if (! $result['ok']) {
            return redirect(OrderAccess::paymentUrl($order))->with('error', $result['error']);
        }

        $this->cartService->clear();
        OrderAccess::grant($request, $order->order_number);

        return redirect(OrderAccess::confirmationUrl($order))
            ->with('success', "Payment successful! Reference: {$result['ref']}");
    }

    public function failed(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        abort_unless(OrderAccess::canAct($request, $order), 403);

        if ($order->payment_status !== 'paid') {
            $order->update(['payment_status' => 'failed']);
        }

        return redirect(OrderAccess::paymentUrl($order))
            ->with('error', $request->input('reason', 'Payment was not completed. You can retry or switch to Cash on Delivery.'));
    }

    public function switchToCod(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        // BUG-008: never by bare order number / link alone.
        abort_unless(OrderAccess::canAct($request, $order), 403);

        if ($order->payment_status === 'paid') {
            return redirect(OrderAccess::confirmationUrl($order));
        }

        $order->update([
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);

        $this->cartService->clear();
        OrderAccess::grant($request, $order->order_number);

        return redirect(OrderAccess::confirmationUrl($order))
            ->with('success', 'Switched to Cash on Delivery. Your order has been placed!');
    }

    public function cancel(Request $request, string $orderNumber)
    {
        $order = Order::where('order_number', $orderNumber)->with('items.variant')->firstOrFail();

        abort_unless(OrderAccess::canAct($request, $order), 403);

        if ($order->payment_status === 'paid') {
            return redirect(OrderAccess::confirmationUrl($order));
        }

        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->order_status !== 'cancelled' && $locked->payment_status !== 'paid') {
                foreach ($order->items as $item) {
                    if ($item->variant) {
                        $item->variant->increment('stock_quantity', $item->quantity);
                    }
                }
                $locked->update([
                    'order_status'   => 'cancelled',
                    'payment_status' => 'failed',
                ]);
            }
        });

        return redirect()->route('cart.index')
            ->with('info', 'Payment cancelled and items remain in your cart.');
    }
}
