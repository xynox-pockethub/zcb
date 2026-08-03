<?php

namespace App\Services;

use App\Models\ConversionDepositIntent;
use App\Models\Merchant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * State authority for merchant-owned crypto deposits that are intended for
 * conversion. These deposits must never enter the normal merchant gateway
 * settlement/sweep path.
 */
class ConversionDepositService
{
    public function __construct(private AssetLedgerService $assets) {}

    public function createIntent(Merchant $merchant, string $asset, string $chain, ?string $expectedAmount = null): ConversionDepositIntent
    {
        $assetKey = $this->assets->assetKey($asset, $chain);
        $definition = AssetLedgerService::ASSETS[$assetKey];
        $amount = $expectedAmount === null
            ? null
            : MoneyService::formatToDecimals($expectedAmount, $definition['decimals']);

        return ConversionDepositIntent::create([
            'uuid' => Str::uuid(),
            'merchant_id' => $merchant->id,
            'asset_key' => $assetKey,
            'asset' => $definition['asset'],
            'chain' => $definition['chain'],
            'decimals' => $definition['decimals'],
            'expected_amount' => $amount,
            'status' => 'created',
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    /**
     * Called only after a matching on-chain transaction has reached required
     * confirmations. No merchant balance is credited at this stage.
     */
    public function markConfirmed(ConversionDepositIntent $intent, string $txHash, string $receivedAmount): ConversionDepositIntent
    {
        $updatedIntent = DB::transaction(function () use ($intent, $txHash, $receivedAmount) {
            $intent = ConversionDepositIntent::whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if (in_array($intent->status, ['sweeping_to_treasury', 'ready_to_convert', 'converted'])) {
                return $intent;
            }
            if ($intent->isExpired()) {
                $intent->update(['status' => 'manual_review', 'failure_reason' => 'Deposit confirmed after expiry']);
                return $intent->fresh();
            }
            $amount = MoneyService::formatToDecimals($receivedAmount, $intent->decimals);
            if ($intent->expected_amount !== null && MoneyService::compare($amount, $intent->expected_amount, $intent->decimals) !== 0) {
                $intent->update(['status' => 'manual_review', 'payment_tx_hash' => $txHash, 'received_amount' => $amount, 'failure_reason' => 'Received amount differs from expected amount']);
                return $intent->fresh();
            }
            $intent->update([
                'payment_tx_hash' => $txHash,
                'received_amount' => $amount,
                'confirmed_at' => now(),
                'status' => 'sweeping_to_treasury',
            ]);
            return $intent->fresh();
        });

        // Dispatch the conversion -> treasury sweep job outside the DB transaction
        try {
            \App\Jobs\SweepConversionToTreasury::dispatch($updatedIntent->id)->onQueue('sweeps');
        } catch (\Throwable $e) {
            // Log and allow manual retry — do not fail the confirmation
            \Log::error('Failed to dispatch SweepConversionToTreasury', ['intent_id' => $updatedIntent->id, 'error' => $e->getMessage()]);
        }

        return $updatedIntent;
    }
}
