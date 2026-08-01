<?php
// app/Jobs/PollKmsAndResolve.php

namespace App\Jobs;

use App\Models\BlockchainTransaction;
use App\Models\PaymentOrder;
use App\Services\SweepResolutionService;
use App\Services\TatumService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PollKmsAndResolve implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 5;
    public int $timeout = 120;

    public function backoff(): array
    {
        return [15, 30, 60, 120, 300];
    }

    public function __construct(
        public readonly string $kmsRef,
        public readonly string $chain,
        public readonly int    $paymentOrderId,
        public readonly int    $hdAddressId,
        public readonly int    $mainWalletId,
        public readonly int    $attemptsDone    = 0,
        public readonly int    $maxAttempts     = 30,
        public readonly int    $intervalSeconds = 10,
        // Feature 3: sweepType distinguishes USDT vs native coin flow
        public readonly string $sweepType       = 'usdt',
    ) {}

    public function handle(TatumService $tatum, SweepResolutionService $resolution): void
    {
        try {
            // Idempotency check
            $btx = BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)->first();

            if ($btx && $btx->tx_hash && in_array($btx->status, ['confirming', 'confirmed'])) {
                Log::info('PollKmsAndResolve: already resolved — skipping', [
                    'kms_ref'    => $this->kmsRef,
                    'tx_hash'    => $btx->tx_hash,
                    'sweep_type' => $this->sweepType,
                ]);
                $this->dispatchConfirm($btx->tx_hash);
                return;
            }

            $status = $tatum->getKmsTransactionStatus($this->kmsRef);

            if (!empty($status['tx_id'])) {
                $txId = $status['tx_id'];

                BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)
                    ->update([
                        'tx_hash' => $txId,
                        'status'  => 'confirming',
                    ]);

                // Update payment order gas tx hash reference
                PaymentOrder::where('sweep_gas_tx_hash', $this->kmsRef)
                    ->update(['sweep_gas_tx_hash' => $txId]);

                // Also update sweep_tx_hash for native coin
                PaymentOrder::where('sweep_tx_hash', $this->kmsRef)
                    ->update(['sweep_tx_hash' => $txId]);

                Log::info('PollKmsAndResolve: KMS ref resolved', [
                    'kms_ref'    => $this->kmsRef,
                    'tx_id'      => $txId,
                    'chain'      => $this->chain,
                    'sweep_type' => $this->sweepType,
                ]);

                $this->dispatchConfirm($txId);
                return;
            }

            // Still pending — re-queue
            if ($this->attemptsDone < $this->maxAttempts) {
                static::dispatch(
                    $this->kmsRef,
                    $this->chain,
                    $this->paymentOrderId,
                    $this->hdAddressId,
                    $this->mainWalletId,
                    $this->attemptsDone + 1,
                    $this->maxAttempts,
                    $this->intervalSeconds,
                    $this->sweepType,
                )->delay(now()->addSeconds($this->intervalSeconds))
                 ->onQueue('sweeps');
                return;
            }

            // Timeout — verify on-chain
            $verified = $resolution->verifyOnChain($this->chain, $this->kmsRef);
            if ($verified) {
                Log::warning('PollKmsAndResolve: timeout but tx verified on-chain', [
                    'kms_ref'    => $this->kmsRef,
                    'sweep_type' => $this->sweepType,
                ]);
                BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)
                    ->update(['status' => 'confirming']);
                $this->dispatchConfirm($this->kmsRef);
                return;
            }

            Log::error('PollKmsAndResolve: max attempts reached', [
                'kms_ref'    => $this->kmsRef,
                'attempts'   => $this->attemptsDone,
                'sweep_type' => $this->sweepType,
            ]);
            BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)
                ->update(['status' => 'kms_failed']);

        } catch (\Exception $e) {
            Log::error('PollKmsAndResolve: exception', [
                'kms_ref'    => $this->kmsRef,
                'error'      => $e->getMessage(),
                'sweep_type' => $this->sweepType,
            ]);

            if ($this->attemptsDone < $this->maxAttempts) {
                static::dispatch(
                    $this->kmsRef,
                    $this->chain,
                    $this->paymentOrderId,
                    $this->hdAddressId,
                    $this->mainWalletId,
                    $this->attemptsDone + 1,
                    $this->maxAttempts,
                    $this->intervalSeconds,
                    $this->sweepType,
                )->delay(now()->addSeconds($this->intervalSeconds))
                 ->onQueue('sweeps');
            }
        }
    }

    // ─── Dispatch Confirm Transaction ─────────────────────────

    /**
     * Feature 3: Route to correct next action based on sweepType.
     *
     * sweepType = 'usdt':
     *   - This was the GAS transaction confirming
     *   - Next: sweep USDT from HD to main
     *   - nextAction = 'after_gas_confirm_sweep'
     *
     * sweepType = 'native_coin':
     *   - This WAS the native coin sweep transaction
     *   - Next: finalize the sweep (update balances)
     *   - nextAction = 'native_coin_finalize'
     */
    private function dispatchConfirm(string $txHash): void
    {
        $nextAction = match ($this->sweepType) {
            'native_coin' => 'native_coin_finalize',
            default       => 'after_gas_confirm_sweep',
        };

        ConfirmTransaction::dispatch(
            $this->chain,
            $txHash,
            $this->paymentOrderId,
            $this->hdAddressId,
            $this->mainWalletId,
            $nextAction,
        )->onQueue('sweeps');
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('PollKmsAndResolve permanently failed', [
            'kms_ref'    => $this->kmsRef,
            'order_id'   => $this->paymentOrderId,
            'sweep_type' => $this->sweepType,
            'error'      => $exception->getMessage(),
        ]);

        BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)
            ->update(['status' => 'kms_failed']);
    }
}