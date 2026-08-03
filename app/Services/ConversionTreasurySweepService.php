<?php

namespace App\Services;

use App\Models\ConversionDepositIntent;
use App\Models\TreasuryWallet;
use Illuminate\Support\Facades\Log;

/**
 * Destination resolver for merchant conversion deposits.
 *
 * IMPORTANT: this module is intentionally separate from SweepService::sweepHdToMain.
 * Normal gateway payments settle through assigned merchant main wallets; conversion
 * deposits must settle to the platform treasury on the exact selected chain.
 */
class ConversionTreasurySweepService
{
    /**
     * Resolve the only permitted custody destination for a conversion deposit.
     * A missing/inactive treasury is a manual-review condition, never a fallback
     * to a merchant main wallet.
     */
    public function resolveDestination(ConversionDepositIntent $intent): TreasuryWallet
    {
        $treasury = TreasuryWallet::where('chain', $intent->chain)
            ->where('is_active', true)
            ->first();

        if (!$treasury) {
            $intent->update([
                'status' => 'manual_review',
                'failure_reason' => "No active treasury wallet for {$intent->asset_key}",
            ]);
            throw new \RuntimeException("Treasury unavailable for {$intent->asset_key}");
        }

        return $treasury;
    }

    /**
     * Called after an on-chain/KMS sweep has been independently confirmed.
     * No conversion is executed here: ExchangeService must consume this explicit
     * ready_to_convert state in a separate idempotent DB transaction.
     */
    public function markTreasurySweepConfirmed(ConversionDepositIntent $intent, string $sweepTxHash): ConversionDepositIntent
    {
        if ($intent->status !== 'sweeping_to_treasury') {
            throw new \LogicException("Cannot complete treasury sweep from status {$intent->status}");
        }

        $intent->update([
            'sweep_tx_hash' => $sweepTxHash,
            'swept_at' => now(),
            'status' => 'ready_to_convert',
        ]);

        Log::info('Conversion deposit treasury sweep confirmed', [
            'intent_id' => $intent->uuid,
            'asset_key' => $intent->asset_key,
            'sweep_tx_hash' => $sweepTxHash,
        ]);

        // Dispatch conversion completion job to atomically settle merchant INR
        try {
            \App\Jobs\CompleteConversionFromIntent::dispatch($intent->id)->onQueue('conversions');
        } catch (\Throwable $e) {
            Log::error('Failed to dispatch CompleteConversionFromIntent', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
        }

        return $intent->fresh();
    }
}
