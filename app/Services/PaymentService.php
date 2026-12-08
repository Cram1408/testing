<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PaymentService
{
    public function isLiveConfigured(): bool
    {
        return !empty(config('services.razorpay.key')) && !empty(config('services.razorpay.secret'));
    }

    /**
     * The simulated gateway is a development aid only (BUG-006). It must
     * never become the payment path merely because live keys are missing.
     */
    public function isSandboxAllowed(): bool
    {
        return app()->environment(['local', 'testing']);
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

        if ($order->gateway_order_id
            && (int) $order->gateway_amount === $amountPaise
            && ($order->gateway_currency ?? 'INR') === 'INR'
            && str_starts_with($order->gateway_order_id, 'order_sbx_') === ! $live) {
            return $this->gatewayPayload($order, $live, $amountPaise);
        }

        if (! $live) {
            if (! $this->isSandboxAllowed()) {
                return [
                    'mode'     => 'unavailable',
                    'amount'   => $amountPaise,
                    'currency' => 'INR',
                ];
            }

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
        )->post('https://api.razorpay.com/v1/orders', [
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
     * Fetch the payment from Razorpay so verify() can check the amount,
     * currency, gateway order and status server-side (BUG-011).
     * Returns null when the fetch is unavailable/fails; callers must
     * fail closed rather than mark the order paid.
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
