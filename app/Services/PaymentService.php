<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    /**
     * BUG-042: outside local/testing only a real rzp_live_ key counts
     * as configured — a test key deployed to production must fail
     * closed, never take "payments" that move no money. In
     * local/testing a rzp_test_ key is the genuine Razorpay test
     * gateway and is allowed.
     */
    public function isLiveConfigured(): bool
    {
        $key = (string) config('services.razorpay.key');
        $secret = (string) config('services.razorpay.secret');

        if ($key === '' || $secret === '') {
            return false;
        }

        if (app()->environment(['local', 'testing'])) {
            return str_starts_with($key, 'rzp_test_') || str_starts_with($key, 'rzp_live_');
        }

        return str_starts_with($key, 'rzp_live_');
    }

    /**
     * The simulated gateway is a development aid only (BUG-006/042).
     * It requires a local/testing environment AND (outside tests)
     * debug mode, so a production deploy accidentally left on
     * APP_ENV=local with APP_DEBUG=false does not regain the sandbox.
     */
    public function isSandboxAllowed(): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        return app()->environment('local') && (bool) config('app.debug');
    }

    public function isOnlinePaymentAvailable(): bool
    {
        return $this->isLiveConfigured() || $this->isSandboxAllowed();
    }

    /**
     * Create (or reuse) the gateway order for this local order and persist
     * the binding (BUG-011): gateway_order_id + amount (paise) + currency
     * are stored on the order so verify() can require an exact match.
     * Reuse avoids invalidating a payment already in progress in another
     * tab; a changed total or a mode switch forces a fresh gateway order.
     *
     * BUG-059: creation is serialised per order with a cache lock so
     * concurrent page loads cannot mint two gateway orders and strand
     * the first payer. (On multi-server deploys the cache store must
     * be shared — database/redis — for this lock to span servers.)
     */
    public function createGatewayOrder(Order $order): array
    {
        $amountPaise = (int) round($order->total_amount * 100);
        $live = $this->isLiveConfigured();

        if (! $live && ! $this->isSandboxAllowed()) {
            return [
                'mode'     => 'unavailable',
                'amount'   => $amountPaise,
                'currency' => 'INR',
            ];
        }

        $lock = Cache::lock('gateway-order:'.$order->id, 20);

        return $lock->block(10, function () use ($order, $amountPaise, $live) {
            $order->refresh();

            if ($order->gateway_order_id
                && (int) $order->gateway_amount === $amountPaise
                && ($order->gateway_currency ?? 'INR') === 'INR'
                && str_starts_with($order->gateway_order_id, 'order_sbx_') === ! $live) {
                return $this->gatewayPayload($order, $live, $amountPaise);
            }

            if (! $live) {
                $order->forceFill([
                    'gateway_order_id' => 'order_sbx_' . Str::random(14),
                    'gateway_amount' => $amountPaise,
                    'gateway_currency' => 'INR',
                ])->save();

                return $this->gatewayPayload($order, false, $amountPaise);
            }

            $response = Http::withBasicAuth(
                config('services.razorpay.key'),
                config('services.razorpay.secret')
            )->timeout(15)->post('https://api.razorpay.com/v1/orders', [
                'amount'          => $amountPaise,
                'currency'        => 'INR',
                'receipt'         => $order->order_number,
                'payment_capture' => 1,
                'notes'           => [
                    'order_number'   => $order->order_number,
                    'customer_email' => $order->customer_email,
                ],
            ]);

            if ($response->failed()) {
                throw new \RuntimeException('Unable to initialize payment gateway. Please try again or choose Cash on Delivery.');
            }

            $data = $response->json();

            if (empty($data['id']) || (int) ($data['amount'] ?? 0) !== $amountPaise
                || ($data['currency'] ?? 'INR') !== 'INR') {
                throw new \RuntimeException('Payment gateway returned an unexpected order. Please try again or choose Cash on Delivery.');
            }

            $order->forceFill([
                'gateway_order_id' => $data['id'],
                'gateway_amount' => (int) $data['amount'],
                'gateway_currency' => $data['currency'] ?? 'INR',
            ])->save();

            return $this->gatewayPayload($order, true, $amountPaise);
        });
    }

    private function gatewayPayload(Order $order, bool $live, int $amountPaise): array
    {
        if (! $live) {
            return [
                'mode'     => 'sandbox',
                'key'      => 'rzp_test_sandbox',
                'order_id' => $order->gateway_order_id,
                'amount'   => $amountPaise,
                'currency' => 'INR',
                'signature_token' => $this->generateSandboxToken($order->order_number, $order->gateway_order_id),
            ];
        }

        return [
            'mode'     => 'razorpay',
            'key'      => config('services.razorpay.key'),
            'order_id' => $order->gateway_order_id,
            'amount'   => $amountPaise,
            'currency' => 'INR',
        ];
    }

    public function verifyRazorpaySignature(string $razorpayOrderId, string $razorpayPaymentId, string $signature): bool
    {
        $secret = config('services.razorpay.secret');
        if (empty($secret)) {
            return false;
        }

        $expected = hash_hmac('sha256', $razorpayOrderId . '|' . $razorpayPaymentId, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * BUG-040: webhook signature is HMAC-SHA256 of the raw request
     * body with the dashboard webhook secret. Unset secret fails
     * closed — an unverifiable webhook settles nothing.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');

        if ($secret === '' || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public function webhookConfigured(): bool
    {
        return (string) config('services.razorpay.webhook_secret') !== '';
    }

    /**
     * Fetch the payment from Razorpay so verify() can check the amount,
     * currency, gateway order and status server-side (BUG-011).
     * Returns null when the fetch is unavailable/fails; callers must
     * fail closed rather than mark the order paid. Callers must fetch
     * BEFORE opening a transaction (BUG-059: no HTTP inside a lock).
     */
    public function fetchRazorpayPayment(string $razorpayPaymentId): ?array
    {
        if (! $this->isLiveConfigured()) {
            return null;
        }

        try {
            $response = Http::withBasicAuth(
                config('services.razorpay.key'),
                config('services.razorpay.secret')
            )->timeout(10)->get('https://api.razorpay.com/v1/payments/' . urlencode($razorpayPaymentId));
        } catch (\Throwable) {
            return null;
        }

        if ($response->failed() || ! is_array($response->json())) {
            return null;
        }

        return $response->json();
    }

    /**
     * BUG-034/040/043/059: settle a captured gateway payment exactly
     * once, atomically. Shared by browser verify() and the webhook so
     * both paths enforce the same state machine and binding checks.
     * 'authorized' is NOT settled here — callers pass captured only.
     *
     * @return array{ok: bool, ref?: string, error?: string, duplicate?: bool}
     */
    public function settleCapturedPayment(
        Order $order,
        string $gatewayOrderId,
        string $paymentId,
        int $amountPaise,
        string $currency,
        string $source,
    ): array {
        try {
            return DB::transaction(function () use ($order, $gatewayOrderId, $paymentId, $amountPaise, $currency, $source) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $expectedPaise = (int) round($locked->total_amount * 100);

                if ($locked->payment_status === 'paid') {
                    // Idempotent only for the very payment that settled it.
                    if ($locked->gateway_payment_id !== null
                        && hash_equals($locked->gateway_payment_id, $paymentId)) {
                        return ['ok' => true, 'ref' => $paymentId, 'duplicate' => true];
                    }

                    return ['ok' => false, 'error' => 'This order has already been paid.'];
                }

                // BUG-034: a cancelled/delivered/shipped order is never
                // resurrected by a late payment. Money captured against
                // it needs a refund/manual review, not a silent revive.
                if (! $locked->isPayable()) {
                    Log::warning('[payment-settle-rejected-state]', [
                        'order_number' => $locked->order_number,
                        'order_status' => $locked->order_status,
                        'payment_status' => $locked->payment_status,
                        'source' => $source,
                    ]);

                    return ['ok' => false, 'error' => 'This order can no longer be paid. If money was debited, please contact support for a refund.'];
                }

                if (! $locked->gateway_order_id
                    || ! hash_equals($locked->gateway_order_id, $gatewayOrderId)
                    || (int) $locked->gateway_amount !== $expectedPaise
                    || $amountPaise !== $expectedPaise
                    || $currency !== 'INR'
                    || ($locked->gateway_currency ?? 'INR') !== 'INR') {
                    return ['ok' => false, 'error' => 'Payment does not match this order. Please retry from the payment page.'];
                }

                // Replay: a gateway payment id may settle exactly one
                // order (also enforced by the unique index).
                if (Order::where('gateway_payment_id', $paymentId)
                    ->whereKeyNot($locked->id)->exists()) {
                    return ['ok' => false, 'error' => 'This payment has already been used for another order.'];
                }

                $notePrefix = $locked->notes ? $locked->notes . "\n" : '';
                $locked->update([
                    'payment_status' => 'paid',
                    'order_status'   => 'processing',
                    'gateway_payment_id' => $paymentId,
                    'expires_at' => null,
                    'notes'          => $notePrefix . "Payment Ref: {$paymentId} ({$source})",
                ]);

                return ['ok' => true, 'ref' => $paymentId];
            });
        } catch (QueryException $e) {
            // BUG-059: concurrent replay hitting the unique index is a
            // clean rejection, not a 500.
            if ($this->isUniqueViolation($e)) {
                return ['ok' => false, 'error' => 'This payment has already been used for another order.'];
            }

            throw $e;
        }
    }

    public function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }

    public function verifySandboxToken(string $orderNumber, string $gatewayOrderId, string $token): bool
    {
        if (! $this->isSandboxAllowed()) {
            return false;
        }

        return hash_equals($this->generateSandboxToken($orderNumber, $gatewayOrderId), $token);
    }

    private function generateSandboxToken(string $orderNumber, string $gatewayOrderId): string
    {
        return hash_hmac('sha256', $orderNumber . '|' . $gatewayOrderId, config('app.key'));
    }
}
