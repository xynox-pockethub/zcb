<?php
// app/Jobs/UpdateGasFeeTracker.php

namespace App\Jobs;

use App\Services\GasFeeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class UpdateGasFeeTracker implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 60;

    public function handle(GasFeeService $gasFeeService): void
    {
        $lock = Cache::lock('update_gas_fees', 55);

        if (!$lock->get()) {
            Log::info("UpdateGasFeeTracker: Already running, skipping");
            return;
        }

        try {
            Log::info("UpdateGasFeeTracker: Updating gas fees for all chains");
            $gasFeeService->updateAll();
            Log::info("UpdateGasFeeTracker: Completed");
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("UpdateGasFeeTracker job failed: " . $exception->getMessage());
    }

    public function backoff(): array
    {
        return [30, 60, 120];
    }
}