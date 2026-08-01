<?php
// app/Jobs/ProcessCreditQueue.php

namespace App\Jobs;

use App\Services\CreditQueueService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessCreditQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    // FIX: Reduced timeout to 90s to match lock TTL
    public int $timeout = 90;

    public function handle(CreditQueueService $creditQueueService): void
    {
        // FIX: Lock TTL must be >= timeout to prevent
        //      lock expiring while job still runs
        $lock = Cache::lock('process_credit_queue', 120);

        if (!$lock->get()) {
            Log::info('ProcessCreditQueue: Already running, skipping');
            return;
        }

        try {
            Log::info('ProcessCreditQueue: Starting batch processing');
            $creditQueueService->processDueBatches();
            Log::info('ProcessCreditQueue: Completed');
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessCreditQueue job failed: ' . $exception->getMessage());
    }
}