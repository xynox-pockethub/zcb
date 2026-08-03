<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\IndpayWebhookEvent;
use App\Models\PaymentOrder;
use App\Services\IndpayPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class IndpayController extends Controller
{
    /**
     * The exact Indpay callback schema/signature is not yet available. This endpoint
     * deliberately treats every callback only as a status-poll trigger: no callback
     * field can credit merchant money without server-to-server status verification.
     */
    public function payin(Request $request, IndpayPaymentService $payments): JsonResponse
    {
        $payload = $request->all();
        $orderId = (string) ($payload['order_id'] ?? $payload['orderId'] ?? '');
        $txnId = (string) ($payload['txn_id'] ?? $payload['txnId'] ?? $payload['utr'] ?? '');
        $event = IndpayWebhookEvent::create([
            'uuid' => Str::uuid(),
            'provider_order_id' => $orderId ?: null,
            'provider_txn_id' => $txnId ?: null,
            'status' => strtoupper((string) ($payload['status'] ?? '')) ?: null,
            'payload' => $payload,
            'source_ip' => $request->ip(),
            'received_at' => now(),
        ]);

        if (blank($orderId)) {
            $event->update(['processing_error' => 'No provider order id in callback']);
            return response()->json(['received' => true]);
        }

        try {
            $order = PaymentOrder::where('indpay_order_id', $orderId)->first();
            if (!$order) {
                $event->update(['processing_error' => 'Unknown provider order id']);
                return response()->json(['received' => true]);
            }
            $payments->verifyAndCredit($order);
            $event->update(['processed_at' => now()]);
        } catch (\Throwable $e) {
            // Return 200 so an undocumented provider retry policy cannot amplify an
            // outage. A scheduled pending-payment poller handles recovery.
            $event->update(['processing_error' => $e->getMessage()]);
        }

        return response()->json(['received' => true]);
    }
}
