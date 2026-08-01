<?php
// app/Jobs/SweepFeesToTreasury.php

namespace App\Jobs;

use App\Services\SweepService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SweepFeesToTreasury implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 1800; // 30 minutes

    public function __construct(
        private int $mainWalletId
    ) {}

    public function handle(SweepService $sweepService): void
    {
        Log::info("SweepFeesToTreasury: starting for wallet #{$this->mainWalletId}");
        $sweepService->sweepFeesToTreasury($this->mainWalletId);
        Log::info("SweepFeesToTreasury: completed for wallet #{$this->mainWalletId}");
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical("SweepFeesToTreasury permanently failed", [
            'wallet_id' => $this->mainWalletId,
            'error'     => $exception->getMessage(),
        ]);

        app(NotificationService::class)->alertAdmin(
            "Fee Sweep Failed — Wallet #{$this->mainWalletId}",
            "Treasury fee sweep permanently failed after max retries.\n\n" .
            "Wallet ID: {$this->mainWalletId}\n" .
            "Error: {$exception->getMessage()}\n\n" .
            "Manual intervention required:\n" .
            "1. Check main wallet balance on-chain\n" .
            "2. Check treasury wallet address\n" .
            "3. Check KMS daemon is running\n" .
            "4. Re-run manually if needed"
        );
    }

    public function backoff(): array
    {
        return [300, 900, 3600]; // 5min, 15min, 1hr
    }

    public function retryUntil(): \DateTime
    {
        return now()->addHours(6);
    }
}