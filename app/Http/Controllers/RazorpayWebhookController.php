<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * BUG-040: Razorpay webhook — the server-to-server source of truth
 * for captured/failed/refunded payments, so a customer who pays and
 * closes the tab still gets a settled order and dashboard refunds
 * sync back. Signature-verified against RAZORPAY_WEBHOOK_SECRET;
 * fails closed (503) when the secret is not configured. Handling is
 * idempotent: Razorpay retries and duplicate deliveries settle once.
 */
class RazorpayWebhookController extends Controller
{
    public function __construct(protected PaymentService $paymentService) {}

    public function handle(Request $request): JsonResponse
    {
        if (! $this->paymentService->webhookConfigured()) {
            Log::error('[razorpay-webhook] RAZORPAY_WEBHOOK_SECRET is not set; refusing webhook.');

            return response()->json(['error' => 'webhook not configured'], 503);
        }

        $rawBody = $request->getContent();
        if (! $this->paymentService->verifyWebhookSignature(
            $rawBody,
            $request->header('X-Razorpay-Signature')
        )) {
            return response()->json(['error' => 'invalid signature'], 400);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload) || empty($payload['event'])) {
            return response()->json(['error' => 'invalid payload'], 400);
        }

        $event = (string) $payload['event'];
        $payment = $payload['payload']['payment']['entity'] ?? null;
        $refund = $payload['payload']['refund']['entity'] ?? null;

        return match ($event) {
            'payment.captured', 'order.paid' => $this->onCaptured($payment, $event),
            'payment.failed' => $this->onFailed($payment),
            'refund.created', 'refund.processed' => $this->onRefund($refund),
            // payment.authorized deliberately does NOT mark paid
            // (BUG-040); other events are acknowledged and ignored.
            default => response()->json(['status' => 'ignored', 'event' => $event]),
        };
    }

    private function onCaptured(?array $payment, string $event): JsonResponse
    {
        if (! is_array($payment)
            || empty($payment['id'])
            || empty($payment['order_id'])
            || ($payment['status'] ?? null) !== 'captured') {
            return response()->json(['status' => 'ignored']);
        }

        $order = Order::where('gateway_order_id', $payment['order_id'])->first()
            ?? Order::where('gateway_payment_id', $payment['id'])->first();

        if (! $order) {
            // Signed but unknown: acknowledge so Razorpay stops
            // retrying, and log for manual reconciliation.
            Log::warning('[razorpay-webhook] captured payment for unknown gateway order', [
                'gateway_order_id' => $payment['order_id'],
                'event' => $event,
            ]);

            return response()->json(['status' => 'unknown-order']);
        }

        $result = $this->paymentService->settleCapturedPayment(
            $order,
            (string) $payment['order_id'],
            (string) $payment['id'],
            (int) ($payment['amount'] ?? 0),
            (string) ($payment['currency'] ?? ''),
            'webhook',
        );

        // Always 200 for a verified webhook: a rejected settlement
        // (e.g. late payment on a cancelled order) is logged by the
        // settlement service for refund/manual review, and retrying
        // the same event would not change the outcome.
        return response()->json([
            'status' => $result['ok'] ? (($result['duplicate'] ?? false) ? 'duplicate' : 'settled') : 'rejected',
        ]);
    }

    private function onFailed(?array $payment): JsonResponse
    {
        if (is_array($payment) && ! empty($payment['order_id'])) {
            $order = Order::where('gateway_order_id', $payment['order_id'])->first();
            if ($order) {
                DB::transaction(function () use ($order) {
                    $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    if ($locked->isPayable()) {
                        $locked->update(['payment_status' => 'failed']);
                    }
                });
            }
        }

        return response()->json(['status' => 'ok']);
    }

    private function onRefund(?array $refund): JsonResponse
    {
        if (! is_array($refund) || empty($refund['payment_id'])) {
            return response()->json(['status' => 'ignored']);
        }

        $order = Order::where('gateway_payment_id', $refund['payment_id'])->first();
        if (! $order) {
            return response()->json(['status' => 'unknown-order']);
        }

        DB::transaction(function () use ($order, $refund) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_status !== 'paid') {
                return;
            }

            $expectedPaise = (int) round($locked->total_amount * 100);
            if ((int) ($refund['amount'] ?? 0) >= $expectedPaise
                && ($refund['currency'] ?? 'INR') === 'INR') {
                $locked->update(['payment_status' => 'refunded']);
            } else {
                // Partial refund: record it, do not claim full refund.
                Log::info('[razorpay-webhook] partial refund recorded', [
                    'order_number' => $locked->order_number,
                    'refund_amount_paise' => (int) ($refund['amount'] ?? 0),
                ]);
                $notePrefix = $locked->notes ? $locked->notes . "\n" : '';
                $locked->update([
                    'notes' => $notePrefix . 'Partial refund via gateway: ₹'
                        . number_format(((int) ($refund['amount'] ?? 0)) / 100, 2),
                ]);
            }
        });

        return response()->json(['status' => 'ok']);
    }
}
