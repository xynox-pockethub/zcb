<?php
// app/Jobs/SendMerchantWebhook.php

namespace App\Jobs;

use App\Models\MerchantWebhook;
use App\Models\WebhookLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
// FIX: Import DB facade explicitly (was using \DB without import)
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SendMerchantWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 30;

    public function __construct(
        private int $webhookLogId
    ) {}

    public function handle(): void
    {
        $log = WebhookLog::find($this->webhookLogId);

        if (!$log) {
            Log::warning("SendMerchantWebhook: Log #{$this->webhookLogId} not found");
            return;
        }

        if ($log->status === 'success') {
            return;
        }

        try {
            $response = Http::withHeaders([
                'Content-Type'        => 'application/json',
                'X-Webhook-Signature' => $log->signature,
                'X-Webhook-Timestamp' => (string) now()->timestamp,
                'X-Webhook-Event'     => $log->event_type,
                'X-Platform-Webhook'  => '1',
            ])
            ->timeout(10)
            ->post($log->url, $log->request_body);

            if ($response->successful()) {
                $log->markSuccess($response->status(), $response->body());

                MerchantWebhook::where('merchant_id', $log->merchant_id)
                    ->update([
                        'last_success_at'      => now(),
                        'consecutive_failures' => 0,
                    ]);

                Log::info('Webhook delivered successfully', [
                    'log_id'      => $this->webhookLogId,
                    'event'       => $log->event_type,
                    'merchant_id' => $log->merchant_id,
                ]);

            } else {
                $this->handleFailure($log, $response->status(), $response->body());
            }

        } catch (\Exception $e) {
            $this->handleFailure($log, null, $e->getMessage());
        }
    }

    // ─── Handle Failure & Schedule Retry ─────────────────────

    private function handleFailure(
        WebhookLog $log,
        ?int       $statusCode,
        string     $body
    ): void {
        $log->markFailed($statusCode, $body);

        // FIX: Use imported DB facade instead of \DB
        MerchantWebhook::where('merchant_id', $log->merchant_id)
            ->update([
                'last_failure_at'      => now(),
                'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            ]);

        // Max 5 attempts
        if ($log->attempt_number >= 5) {
            Log::error('Webhook max retries reached', [
                'log_id'      => $this->webhookLogId,
                'event'       => $log->event_type,
                'merchant_id' => $log->merchant_id,
            ]);

            app(\App\Services\NotificationService::class)->send(
                $log->merchant_id,
                'security_alert',
                "Webhook delivery failed for event: {$log->event_type}"
            );
            return;
        }

        // Schedule retry with exponential backoff
        $delays = [0, 30, 120, 600, 1800];
        $delay  = $delays[$log->attempt_number] ?? 1800;

        $nextLog = WebhookLog::create([
            'merchant_id'    => $log->merchant_id,
            'event_type'     => $log->event_type,
            'reference_type' => $log->reference_type,
            'reference_id'   => $log->reference_id,
            'url'            => $log->url,
            'signature'      => $log->signature,
            'request_body'   => $log->request_body,
            'status'         => 'pending',
            'attempt_number' => $log->attempt_number + 1,
            'next_retry_at'  => now()->addSeconds($delay),
        ]);

        static::dispatch($nextLog->id)
            ->delay(now()->addSeconds($delay))
            ->onQueue('webhooks');

        Log::info('Webhook retry scheduled', [
            'log_id'      => $this->webhookLogId,
            'next_log_id' => $nextLog->id,
            'delay'       => $delay,
            'attempt'     => $log->attempt_number + 1,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('SendMerchantWebhook job failed: ' . $exception->getMessage(), [
            'log_id' => $this->webhookLogId,
        ]);
    }
}