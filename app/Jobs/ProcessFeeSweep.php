<?php

namespace App\Jobs;

use App\Models\FeeLedger;
use App\Models\TreasuryLedger;
use App\Models\TreasurySweepBatch;
use App\Models\TreasuryWallet;
use App\Services\MoneyService;
use App\Services\SweepService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessFeeSweep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $batchId,
        public string $txRef,
        public int $mainWalletId,
        public int $treasuryWalletId,
        public string $chain,
        public string $totalAmount,
        public array $feeIds,
    ) {}

    public function handle(SweepService $sweepService): void
    {
        $batch = TreasurySweepBatch::find($this->batchId);

        if (!$batch) {
            Log::warning('Fee sweep batch not found for processing', ['batch_id' => $this->batchId]);
            return;
        }

        if ($batch->status === 'completed') {
            return;
        }

        $sweepService->finalizeFeeSweepBatch(
            $batch,
            $this->txRef,
            $this->mainWalletId,
            $this->treasuryWalletId,
            $this->chain,
            $this->totalAmount,
            $this->feeIds,
        );
    }
}
