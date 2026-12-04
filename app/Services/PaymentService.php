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

    public function createGatewayOrder(Order $order): array
    {
        $amountPaise = (int) round($order->total_amount * 100);

        if (!$this->isLiveConfigured()) {
            $sandboxOrderId = 'order_sbx_' . Str::random(14);

            return [
                'mode'     => 'sandbox',
                'key'      => 'rzp_test_sandbox',
                'order_id' => $sandboxOrderId,
                'amount'   => $amountPaise,
                'currency' => 'INR',
                'signature_token' => $this->generateSandboxToken($order->order_number, $sandboxOrderId),
            ];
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

        return [
            'mode'     => 'razorpay',
            'key'      => config('services.razorpay.key'),
            'order_id' => $data['id'],
            'amount'   => $data['amount'],
            'currency' => $data['currency'] ?? 'INR',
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

    public function verifySandboxToken(string $orderNumber, string $gatewayOrderId, string $token): bool
    {
        return hash_equals($this->generateSandboxToken($orderNumber, $gatewayOrderId), $token);
    }

    private function generateSandboxToken(string $orderNumber, string $gatewayOrderId): string
    {
        return hash_hmac('sha256', $orderNumber . '|' . $gatewayOrderId, config('app.key'));
    }
}

