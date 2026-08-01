<?php
// app/Jobs/SweepHdToMain.php

namespace App\Jobs;

use App\Models\PaymentOrder;
use App\Services\SweepService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SweepHdToMain implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 1800; // 30 minutes

    public function __construct(
        private int $paymentOrderId
    ) {}

    public function handle(SweepService $sweepService): void
    {
        $order = PaymentOrder::find($this->paymentOrderId);

        if (!$order) {
            Log::warning("SweepHdToMain: Order #{$this->paymentOrderId} not found");
            return;
        }

        // Skip if already swept or not in correct state
        if (!in_array($order->sweep_status, ['pending', 'gas_sent', 'in_progress'])) {
            Log::info("SweepHdToMain: Order #{$this->paymentOrderId} already processed", [
                'sweep_status' => $order->sweep_status,
            ]);
            return;
        }

        Log::info("SweepHdToMain: Processing order #{$this->paymentOrderId}");

        $sweepService->sweepHdToMain($this->paymentOrderId);
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical("SweepHdToMain job failed permanently for order #{$this->paymentOrderId}", [
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);

        // Mark sweep as failed
        PaymentOrder::where('id', $this->paymentOrderId)
            ->update(['sweep_status' => 'failed']);

        // Alert admin
        app(\App\Services\NotificationService::class)->alertAdmin(
            "Sweep Failed - Order #{$this->paymentOrderId}",
            "HD address sweep permanently failed.\n\n" .
            "Order ID: {$this->paymentOrderId}\n" .
            "Error: {$exception->getMessage()}\n\n" .
            "Manual intervention required."
        );
    }

    public function retryUntil(): \DateTime
    {
        return now()->addHours(6);
    }

    public function backoff(): array
    {
        return [60, 300, 900]; // 1min, 5min, 15min
    }
}