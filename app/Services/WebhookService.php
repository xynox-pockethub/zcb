<?php
// app/Services/WebhookService.php

namespace App\Services;

use App\Models\MerchantWebhook;
use App\Models\WebhookLog;
use App\Jobs\SendMerchantWebhook;
use Illuminate\Support\Str;

class WebhookService
{
    // ─── Dispatch Webhook Event ───────────────────────────────

    public function dispatch(
        int    $merchantId,
        string $event,
        array  $data
    ): void {
        $webhook = MerchantWebhook::where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->first();

        if (!$webhook || !$webhook->isSubscribedTo($event)) {
            return;
        }

        $payload = [
            'event'      => $event,
            'webhook_id' => Str::uuid(),
            'timestamp'  => now()->toIso8601String(),
            'data'       => $data,
        ];

        $payloadJson = json_encode($payload);
        $signature   = $webhook->sign($payloadJson);

        // Create log entry
        $log = WebhookLog::create([
            'merchant_id'    => $merchantId,
            'event_type'     => $event,
            'url'            => $webhook->url,
            'signature'      => $signature,
            'request_body'   => $payload,
            'status'         => 'pending',
            'attempt_number' => 1,
        ]);

        // Dispatch job
        SendMerchantWebhook::dispatch($log->id)->onQueue('webhooks');
    }

    // ─── Build & Sign Payload ─────────────────────────────────

    public function buildPayload(string $event, array $data): array
    {
        return [
            'event'      => $event,
            'webhook_id' => Str::uuid(),
            'timestamp'  => now()->toIso8601String(),
            'data'       => $data,
        ];
    }

    // ─── Verify Incoming Webhook Signature ───────────────────

    public function verifySignature(
        string $payload,
        string $signature,
        string $secret
    ): bool {
        $expected = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $signature);
    }
}