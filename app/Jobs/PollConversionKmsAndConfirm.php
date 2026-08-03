<?php
// app/Jobs/PollConversionKmsAndConfirm.php

namespace App\Jobs;

use App\Models\BlockchainTransaction;
use App\Models\ConversionDepositIntent;
use App\Services\ConversionTreasurySweepService;
use App\Services\TatumService;
use App\Services\WalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PollConversionKmsAndConfirm implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 12;
    // timeout a bit longer to allow polling on slow KMS
    public int $timeout = 900;

    public function __construct(
        public readonly string $kmsRef,
        public readonly int    $intentId,
        public readonly string $chain,
        public readonly int    $hdAddressId,
        public readonly int    $toTreasuryWalletId
    ) {}

    public function handle(TatumService $tatum, WalletService $walletService, ConversionTreasurySweepService $resolver): void
    {
        $intent = ConversionDepositIntent::find($this->intentId);
        if (!$intent) {
            Log::warning('PollConversionKmsAndConfirm: intent not found', ['intent_id' => $this->intentId]);
            return;
        }

        // Wait for KMS to return a txId
        $kmsStatus = null;
        $txHash = null;

        $pollAttempts = 0;
        while ($pollAttempts < 10) {
            $status = $tatum->getKmsTransactionStatus($this->kmsRef);
            $pollAttempts++;

            if (!empty($status['tx_id'])) {
                $txHash = $status['tx_id'];
                break;
            }

            if (($status['completed'] ?? false) && empty($status['tx_id'])) {
                // Completed but no tx_id — mark as failed
                break;
            }

            sleep(15);
        }

        if (!$txHash) {
            Log::error('PollConversionKmsAndConfirm: KMS did not emit txId', ['kms_ref' => $this->kmsRef, 'intent_id' => $this->intentId]);
            // Update blockchain transaction if present
            BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)->update(['status' => 'failed', 'error_message' => 'KMS did not emit txId']);
            $intent->update(['status' => 'manual_review', 'failure_reason' => 'KMS did not produce tx id']);
            return;
        }

        // Persist tx hash on blockchain transaction
        $btx = BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)->first();
        if ($btx) {
            $btx->update(['tx_hash' => $txHash, 'status' => 'confirming']);
        } else {
            $btx = BlockchainTransaction::create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'conversion_id' => $intent->conversion_id ?? null,
                'merchant_id' => $intent->merchant_id ?? null,
                'tx_type' => 'sweep_hd_to_treasury',
                'chain' => $this->chain,
                'token' => $intent->asset,
                'from_address' => null,
                'to_address' => null,
                'amount' => $intent->received_amount ?? null,
                'tx_hash' => $txHash,
                'kms_tx_ref' => $this->kmsRef,
                'status' => 'confirming',
            ]);
        }

        // Poll for confirmations
        $required = $walletService->getRequiredConfirmations($this->chain, $intent->asset ?? 'USDT');
        $confirmed = 0;
        $confirmAttempts = 0;

        while ($confirmAttempts < 60) {
            $blockNumber = $tatum->getTransactionBlock($this->chain, $txHash);
            if ($blockNumber === null) {
                sleep(10);
                $confirmAttempts++;
                continue;
            }

            $confirmed = $walletService->getConfirmations($this->chain, $txHash, $blockNumber);
            if ($confirmed >= $required) {
                // Mark confirmed
                $btx->update(['confirmations' => $confirmed, 'required_confirmations' => $required, 'status' => 'confirmed', 'confirmed_at' => now()]);

                try {
                    $resolver->markTreasurySweepConfirmed($intent, $txHash);
                    $intent->update(['status' => 'ready_to_convert']);
                } catch (\Throwable $e) {
                    Log::error('PollConversionKmsAndConfirm: markTreasurySweepConfirmed failed', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
                    $btx->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
                    $intent->update(['status' => 'manual_review', 'failure_reason' => 'Failed to finalize treasury sweep']);
                }

                return;
            }

            // wait and retry
            sleep(15);
            $confirmAttempts++;
        }

        // If we get here, confirmations did not reach required threshold in time
        Log::error('PollConversionKmsAndConfirm: confirmations not reached in time', ['tx_hash' => $txHash, 'required' => $required]);
        $btx->update(['confirmations' => $confirmed, 'required_confirmations' => $required, 'status' => 'failed', 'error_message' => 'Confirmations not reached']);
        $intent->update(['status' => 'manual_review', 'failure_reason' => 'Sweep confirmations timeout']);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('PollConversionKmsAndConfirm job failed permanently', ['kms_ref' => $this->kmsRef, 'intent_id' => $this->intentId, 'error' => $exception->getMessage()]);
        BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)->update(['status' => 'failed', 'error_message' => $exception->getMessage()]);
        ConversionDepositIntent::whereKey($this->intentId)->update(['status' => 'manual_review', 'failure_reason' => 'Poll job fatal error']);
    }
}
