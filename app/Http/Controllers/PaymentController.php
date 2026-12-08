<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CartService;
use App\Services\OrderLifecycleService;
use App\Services\PaymentService;
use App\Services\SettingService;
use App\Support\OrderAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentService $paymentService,
        protected CartService $cartService,
        protected OrderLifecycleService $lifecycle,
    ) {}

    /**
     * BUG-060: unknown order and existing-but-not-yours are the same
     * 404, so the endpoint is not an order-existence oracle.
     */
    private function findAccessible(Request $request, string $orderNumber, bool $actions = false): Order
    {
        $order = Order::where('order_number', $orderNumber)->first();

        abort_unless($order && ($actions
            ? OrderAccess::canAct($request, $order)
            : OrderAccess::canView($request, $order, 'payment')), 404);

        return $order;
    }

    public function show(Request $request, string $orderNumber)
    {
        $order = $this->findAccessible($request, $orderNumber);
        $order->load(['items.product', 'items.variant']);

        // Arriving via the signed payment link establishes the scoped,
        // expiring session grant the POST actions require (BUG-039:
        // capped at the link's own expiry, payment purpose only).
        if ($request->hasValidSignature()) {
            OrderAccess::grant($request, $order->order_number, actions: true,
                scopes: ['payment'],
                expiresAt: OrderAccess::linkExpiry($request) ?? now()->addHours(2));
        }

        // BUG-033: an unpaid order past its window is cancelled and
        // its stock released instead of being payable forever.
        if ($this->lifecycle->expireIfDue($order)) {
            return redirect()->route('cart.index')
                ->with('error', 'This order expired before payment and was cancelled. Please place a new order.');
        }

        if ($order->payment_status === 'paid' || $order->payment_method === 'cod') {
            return redirect(OrderAccess::confirmationUrl($order));
        }

        // BUG-034: cancelled/shipped/delivered orders get no gateway.
        if (! $order->isPayable()) {
            return redirect(OrderAccess::confirmationUrl($order))
                ->with('error', 'This order can no longer be paid online.');
        }

        try {
            $gateway = $this->paymentService->createGatewayOrder($order);
        } catch (\Throwable $e) {
            return redirect()->route('checkout.index')->with('error', $e->getMessage());
        }

        $enableCod = (bool) SettingService::get('enable_cod', true);

        return view('payment.checkout', compact('order', 'gateway', 'enableCod'));
    }

    public function verify(Request $request, string $orderNumber)
    {
        $order = $this->findAccessible($request, $orderNumber, actions: true);

        $this->lifecycle->expireIfDue($order);
        $order->refresh();

        $live = $this->paymentService->isLiveConfigured();

        // BUG-006/042 fail closed: no usable live keys outside
        // local/testing means online payment is unavailable.
        if (! $live && ! $this->paymentService->isSandboxAllowed()) {
            return redirect(OrderAccess::paymentUrl($order))
                ->with('error', 'Online payment is not available right now. Please choose Cash on Delivery.');
        }

        $validated = $live
            ? $request->validate([
                'razorpay_order_id'   => 'required|string|max:100',
                'razorpay_payment_id' => 'required|string|max:100',
                'razorpay_signature'  => 'required|string|max:255',
            ])
            : $request->validate([
                'gateway_order_id' => 'required|string|max:100',
                'sandbox_token'    => 'required|string|max:255',
            ]);

        if ($live) {
            $result = $this->verifyLive($order, $validated);
        } else {
            $result = $this->verifySandbox($order, $validated);
        }

        if (! $result['ok']) {
            return redirect(OrderAccess::paymentUrl($order))->with('error', $result['error']);
        }

        $this->cartService->clear();
        OrderAccess::grant($request, $order->order_number,
            scopes: ['confirmation', 'invoice', 'tracking'],
            expiresAt: now()->addHours(24));

        return redirect(OrderAccess::confirmationUrl($order))
            ->with('success', "Payment successful! Reference: {$result['ref']}");
    }

    private function verifyLive(Order $order, array $validated): array
    {
        $gatewayOrderId = $validated['razorpay_order_id'];
        $paymentId = $validated['razorpay_payment_id'];

        if (! $this->paymentService->verifyRazorpaySignature(
            $gatewayOrderId,
            $paymentId,
            $validated['razorpay_signature']
        )) {
            $this->markFailedIfPayable($order);

            return ['ok' => false, 'error' => 'Payment signature verification failed. Please try again.'];
        }

        // BUG-059: confirm with Razorpay BEFORE any transaction/lock.
        // BUG-040: 'authorized' is not paid — captured only.
        $payment = $this->paymentService->fetchRazorpayPayment($paymentId);
        if ($payment === null
            || ($payment['order_id'] ?? null) !== $gatewayOrderId
            || ($payment['currency'] ?? null) !== 'INR'
            || ($payment['status'] ?? null) !== 'captured') {
            return ['ok' => false, 'error' => 'Payment could not be confirmed with the gateway. Please contact support if money was debited.'];
        }

        return $this->paymentService->settleCapturedPayment(
            $order,
            $gatewayOrderId,
            $paymentId,
            (int) ($payment['amount'] ?? 0),
            (string) ($payment['currency'] ?? ''),
            'browser-verify',
        );
    }

    private function verifySandbox(Order $order, array $validated): array
    {
        // Sandbox (gated to local/testing+debug): still bound to the
        // gateway order stored for this order, settled atomically
        // under the same state machine as live payments.
        return DB::transaction(function () use ($order, $validated) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $expectedPaise = (int) round($locked->total_amount * 100);

            if ($locked->payment_status === 'paid') {
                return ['ok' => true, 'ref' => $locked->gateway_payment_id];
            }

            if (! $locked->isPayable()) {
                return ['ok' => false, 'error' => 'This order can no longer be paid.'];
            }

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
            $notePrefix = $locked->notes ? $locked->notes . "\n" : '';
            $locked->update([
                'payment_status' => 'paid',
                'order_status'   => 'processing',
                'gateway_payment_id' => $paymentRef,
                'expires_at' => null,
                'notes'          => $notePrefix . "Payment Ref: {$paymentRef} (sandbox)",
            ]);

            return ['ok' => true, 'ref' => $paymentRef];
        });
    }

    /** Atomic failed-marking that can never overwrite a paid order. */
    private function markFailedIfPayable(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->isPayable()) {
                $locked->update(['payment_status' => 'failed']);
            }
        });
    }

    public function failed(Request $request, string $orderNumber)
    {
        $order = $this->findAccessible($request, $orderNumber, actions: true);

        // BUG-034/043: only a still-payable order can move to failed,
        // atomically — never a paid/delivered/cancelled one. A failed
        // attempt is not definitive (retry/COD remain), so stock is
        // released by cancel/expiry, not here.
        $this->markFailedIfPayable($order);

        // BUG-066 residual: bound and sanitise the flashed reason.
        $reason = trim(strip_tags((string) $request->input('reason', '')));
        $reason = preg_replace('/\s+/', ' ', $reason);
        if ($reason === '' || mb_strlen($reason) > 200) {
            $reason = 'Payment was not completed. You can retry or switch to Cash on Delivery.';
        }

        return redirect(OrderAccess::paymentUrl($order))->with('error', $reason);
    }

    public function switchToCod(Request $request, string $orderNumber)
    {
        $order = $this->findAccessible($request, $orderNumber, actions: true);

        $this->lifecycle->expireIfDue($order);
        $order->refresh();

        if ($order->payment_status === 'paid' || $order->payment_method === 'cod') {
            return redirect(OrderAccess::confirmationUrl($order));
        }

        // BUG-038: the COD switch respects the store setting.
        if (! SettingService::get('enable_cod', true)) {
            return redirect(OrderAccess::paymentUrl($order))
                ->with('error', 'Cash on Delivery is not available right now.');
        }

        // BUG-034/043: atomic conditional transition, pending only.
        $switched = DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isSwitchableToCod()) {
                return false;
            }

            $locked->update([
                'payment_method' => 'cod',
                'payment_status' => 'pending',
                // COD orders get the COD reservation window from now.
                'expires_at' => now()->addHours((int) config('payments.cod_order_expiry_hours', 72)),
            ]);

            return true;
        });

        if (! $switched) {
            return redirect(OrderAccess::confirmationUrl($order))
                ->with('error', 'This order can no longer be switched to Cash on Delivery.');
        }

        $this->cartService->clear();
        OrderAccess::grant($request, $order->order_number,
            scopes: ['confirmation', 'invoice', 'tracking'],
            expiresAt: now()->addHours(24));

        return redirect(OrderAccess::confirmationUrl($order))
            ->with('success', 'Switched to Cash on Delivery. Your order has been placed!');
    }

    public function cancel(Request $request, string $orderNumber)
    {
        $order = $this->findAccessible($request, $orderNumber, actions: true);

        if ($order->payment_status === 'paid') {
            return redirect(OrderAccess::confirmationUrl($order));
        }

        // BUG-034: delivered/shipped orders cannot be cancelled here;
        // BUG-043: restock is one-time under lock.
        if (! $this->lifecycle->cancelWithRestock($order, 'customer-cancel')) {
            return redirect(OrderAccess::confirmationUrl($order))
                ->with('error', 'This order can no longer be cancelled.');
        }

        return redirect()->route('cart.index')
            ->with('info', 'Payment cancelled and items remain in your cart.');
    }
}
