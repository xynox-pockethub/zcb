<?php
// app/Jobs/PollTreasuryPayoutKmsAndConfirm.php

namespace App\Jobs;

use App\Models\BlockchainTransaction;
use App\Models\Conversion;
use App\Models\ConversionDepositIntent;
use App\Models\MainWallet;
use App\Models\MerchantSettlementWallet;
use App\Models\TreasuryWallet;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PollTreasuryPayoutKmsAndConfirm implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 12;
    public int $timeout = 900;

    public function __construct(
        public readonly string $kmsRef,
        public readonly int $conversionId,
        public readonly int $treasuryWalletId,
        public readonly int $mainWalletId,
        public readonly string $chain,
        public readonly string $grossUsdt,
        public readonly string $netUsdt,
        public readonly int $merchantId
    ) {}

    public function handle(\App\Services\TatumService $tatum, \App\Services\WalletService $walletService): void
    {
        $conversion = Conversion::find($this->conversionId);
        if (!$conversion) {
            Log::warning('PollTreasuryPayoutKmsAndConfirm: conversion not found', ['conversion_id' => $this->conversionId]);
            return;
        }

        // Poll KMS for tx id
        $txHash = null;
        $start = time();
        while (time() - $start < 300) {
            $status = $tatum->getKmsTransactionStatus($this->kmsRef);
            if (!empty($status['tx_id'])) {
                $txHash = $status['tx_id'];
                break;
            }
            if (($status['completed'] ?? false) && empty($status['tx_id'])) {
                break; // failed
            }
            sleep(10);
        }

        $btx = BlockchainTransaction::where('kms_tx_ref', $this->kmsRef)->first();
        if (!$txHash) {
            Log::error('PollTreasuryPayoutKmsAndConfirm: KMS did not yield tx id', ['kms_ref' => $this->kmsRef]);
            if ($btx) $btx->update(['status' => 'failed', 'error_message' => 'KMS did not yield tx id']);
            Conversion::whereKey($this->conversionId)->update([
                'status' => 'manual_review',
                'payout_status' => 'manual_review',
            ]);
            // Optionally revert treasury reservation here — manual ops preferred
            return;
        }

        if ($btx) {
            $btx->update(['tx_hash' => $txHash, 'status' => 'confirming']);
        }

        // Poll for confirmations
        $required = $walletService->getRequiredConfirmations($this->chain, 'USDT');
        $confirmed = 0;
        $attempts = 0;
        while ($attempts < 60) {
            $blockNumber = $tatum->getTransactionBlock($this->chain, $txHash);
            if ($blockNumber === null) { sleep(10); $attempts++; continue; }
            $confirmed = $walletService->getConfirmations($this->chain, $txHash, $blockNumber);
            if ($confirmed >= $required) {
                // Finalize: credit main wallet and merchant, mark conversion completed
                try {
                    \DB::transaction(function () use ($btx) {
                        $main = MainWallet::whereKey($this->mainWalletId)->lockForUpdate()->first();
                        $treasury = TreasuryWallet::whereKey($this->treasuryWalletId)->lockForUpdate()->first();

                        // Increase main wallet cached balance
                        $mainBefore = $main->cached_usdt_balance ?? '0';
                        $main->increment('cached_usdt_balance', 0); // ensure attribute exists
                        $main->refresh();
                        // direct DB update to preserve decimals
                        \DB::statement('UPDATE main_wallets SET cached_usdt_balance = cached_usdt_balance + ?, balance_updated_at = ? WHERE id = ?', [$this->grossUsdt, now(), $main->id]);

                        // Credit merchant settlement wallet USDT (net amount)
                        $wallet = MerchantSettlementWallet::where('merchant_id', $this->merchantId)->lockForUpdate()->first();
                        $before = $wallet->usdt_available;
                        \DB::statement('UPDATE merchant_settlement_wallets SET usdt_available = usdt_available + ?, usdt_total_received = usdt_total_received + ? WHERE merchant_id = ?', [$this->netUsdt, $this->netUsdt, $this->merchantId]);

                        // Settlement ledger entry
                        \App\Models\SettlementWalletLedger::create([
                            'merchant_id' => $this->merchantId,
                            'currency' => 'USDT',
                            'entry_type' => 'credit_conversion_in',
                            'amount' => $this->netUsdt,
                            'balance_before' => $before,
                            'balance_after' => \App\Services\MoneyService::add($before, $this->netUsdt, 6),
                            'reference_type' => 'conversion',
                            'reference_id' => $this->conversionId,
                            'reference_uuid' => $conversion->uuid ?? null,
                            'description' => 'USDT credited after treasury payout',
                            'created_by' => 'system',
                        ]);

                        if ($btx) {
                            $btx->update(['confirmations' => $confirmed, 'required_confirmations' => $required, 'status' => 'confirmed', 'confirmed_at' => now()]);
                        }

                        // Mark conversion complete
                        Conversion::whereKey($this->conversionId)->update([
                            'status' => 'completed',
                            'completed_at' => now(),
                            'payout_status' => 'ready_withdrawal',
                        ]);
                    });

                    Log::info('PollTreasuryPayoutKmsAndConfirm: payout confirmed and conversion completed', ['conversion_id' => $this->conversionId, 'tx_hash' => $txHash]);
                    return;
                } catch (\Throwable $e) {
                    Log::error('PollTreasuryPayoutKmsAndConfirm: finalize failed', ['error' => $e->getMessage()]);
                    if ($btx) $btx->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
                    Conversion::whereKey($this->conversionId)->update([
                        'status' => 'manual_review',
                        'payout_status' => 'manual_review',
                    ]);
                    return;
                }
            }
            sleep(15);
            $attempts++;
        }

        // Confirm timeout
        if ($btx) $btx->update(['status' => 'failed', 'error_message' => 'Confirmations timeout']);
        Conversion::whereKey($this->conversionId)->update([
            'status' => 'manual_review',
            'payout_status' => 'manual_review',
        ]);
        Log::error('PollTreasuryPayoutKmsAndConfirm: confirmations not reached in time', ['conversion_id' => $this->conversionId]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('PollTreasuryPayoutKmsAndConfirm job failed permanently', ['conversion_id' => $this->conversionId, 'error' => $exception->getMessage()]);
        Conversion::whereKey($this->conversionId)->update([
            'status' => 'manual_review',
            'payout_status' => 'manual_review',
        ]);
    }
}
