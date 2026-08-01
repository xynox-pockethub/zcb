<?php

namespace App\Services;

use App\Jobs\ProcessFeeSweep;
use App\Models\BlockchainTransaction;
use App\Models\FeeLedger;
use App\Models\MainWallet;
use App\Models\NonceTracker;
use App\Models\TreasuryLedger;
use App\Models\TreasurySweepBatch;
use App\Models\TreasuryWallet;
use App\Support\LogSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FeeSweepService
{
    public function __construct(
        private TatumService $tatum,
        private WalletService $walletService,
        private SweepResolutionService $sweepResolutionService,
    ) {}

    public function sweepFeesToTreasury(int $mainWalletId): void
    {
        $mainWallet = MainWallet::findOrFail($mainWalletId);
        $chain = $mainWallet->chain;
        $treasuryWallet = TreasuryWallet::getForChain($chain);

        $fees = FeeLedger::where('main_wallet_id', $mainWalletId)
            ->where('swept_to_treasury', false)
            ->where('currency', 'USDT')
            ->get();

        if ($fees->isEmpty()) {
            return;
        }

        // Sum amounts using MoneyService to preserve precision
        $totalAmountStr = $fees->reduce(function ($carry, $item) {
            return \App\Services\MoneyService::add($carry, $item->amount, 6);
        }, '0');

        $onChainBalance = $this->tatum->getUsdtBalance($chain, $mainWallet->address);
        // Compare using MoneyService to avoid string/float confusion
        if (\App\Services\MoneyService::compare($onChainBalance, $totalAmountStr, 6) === -1) {
            Log::error('Insufficient balance for fee sweep', LogSanitizer::sanitize([
                'wallet' => $mainWalletId,
                'on_chain' => $onChainBalance,
                'fees_total' => $totalAmountStr,
            ]));
            return;
        }

        $nonce = $this->getNonce($chain, $mainWallet->address);
        $fee = [];
        if (in_array($chain, ['BEP20', 'ERC20'])) {
            $fee = $this->tatum->estimateEvmTokenFee(
                $chain,
                $mainWallet->address,
                $treasuryWallet->address,
                $totalAmountStr,
            );
        }

        $feeIds = $fees->pluck('id')->all();
        $txRef = null;
        $batch = null;

        DB::transaction(function () use ($mainWallet, $treasuryWallet, $fees, $totalAmountStr, $chain, $nonce, $fee, &$txRef, &$batch): void {
            $batch = TreasurySweepBatch::create([
                'uuid' => Str::uuid(),
                'chain' => $chain,
                'from_main_wallet_id' => $mainWallet->id,
                'to_treasury_wallet_id' => $treasuryWallet->id,
                'total_fees_usdt' => $totalAmountStr,
                'fee_entry_count' => $fees->count(),
                'customer_gas_fees' => \App\Services\MoneyService::formatToDecimals($fees->where('fee_type', 'customer_gas_fee')->reduce(fn($c, $i) => \App\Services\MoneyService::add($c, $i->amount, 6), '0'), 6),
                'merchant_platform_fees' => \App\Services\MoneyService::formatToDecimals($fees->where('fee_type', 'merchant_platform_fee')->reduce(fn($c, $i) => \App\Services\MoneyService::add($c, $i->amount, 6), '0'), 6),
                'conversion_fees_usdt' => \App\Services\MoneyService::formatToDecimals($fees->where('fee_type', 'conversion_fee_usdt')->reduce(fn($c, $i) => \App\Services\MoneyService::add($c, $i->amount, 6), '0'), 6),
                'status' => 'broadcasting',
            ]);
             
            try {
                $txRef = $this->tatum->sendUsdt(
                    chain: $chain,
                    toAddress: $treasuryWallet->address,
                    amount: $totalAmountStr,
                    signatureId: $mainWallet->tatum_signature_id,
                    nonce: $nonce,
                    hdIndex: null,
                    fee: $fee,
                    feeLimit: 100,
                );
            } catch (\Exception $e) {
                $batch->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
                throw $e;
            }

            BlockchainTransaction::create([
                'uuid' => Str::uuid(),
                'treasury_sweep_batch_id' => $batch->id,
                'tx_type' => 'sweep_fees_to_treasury',
                'chain' => $chain,
                'token' => 'USDT',
                'from_address' => $mainWallet->address,
                'to_address' => $treasuryWallet->address,
                'amount' => $totalAmountStr,
                'kms_tx_ref' => $txRef,
                'tx_hash' => null,
                'status' => 'broadcasting',
            ]);

            $batch->update(['status' => 'confirming']);
        });

        ProcessFeeSweep::dispatch(
            $batch->id,
            $txRef,
            $mainWallet->id,
            $treasuryWallet->id,
            $chain,
            $totalAmountStr,
            $feeIds,
        )->onQueue('sweeps');

        Log::info('Fee sweep to treasury submitted for processing', LogSanitizer::sanitize([
            'main_wallet' => $mainWalletId,
            'amount' => $totalAmountStr,
            'chain' => $chain,
            'batch_id' => $batch?->id,
        ]));
    }

    public function finalizeFeeSweepBatch(
        TreasurySweepBatch $batch,
        string $txRef,
        int $mainWalletId,
        int $treasuryWalletId,
        string $chain,
        string $totalAmountStr,
        array $feeIds,
    ): void {
        $mainWallet = MainWallet::findOrFail($mainWalletId);
        $treasuryWallet = TreasuryWallet::findOrFail($treasuryWalletId);
        $fees = FeeLedger::whereIn('id', $feeIds)->get();

        $txId = $this->sweepResolutionService->resolveTxId($chain, $txRef, 'sweep_fees_to_treasury');

        DB::transaction(function () use ($batch, $fees, $mainWallet, $treasuryWallet, $chain, $totalAmountStr, $txId): void {
            $fees->each(fn ($fee) => $fee->update([
                'swept_to_treasury' => true,
                'swept_at' => now(),
                'sweep_batch_id' => $batch->id,
            ]));

            $before = MoneyService::formatToDecimals($treasuryWallet->cached_usdt_balance, 6);
            $after = MoneyService::add($before, $totalAmountStr, 6);

            $treasuryWallet->update([
                'cached_usdt_balance' => $after,
                'balance_updated_at' => now(),
            ]);

            TreasuryLedger::create([
                'treasury_wallet_id' => $treasuryWallet->id,
                'chain' => $chain,
                'entry_type' => 'credit_fee_sweep',
                'amount' => $totalAmountStr,
                'balance_before' => $before,
                'balance_after' => $after,
                'reference_type' => 'treasury_sweep_batch',
                'reference_id' => $batch->id,
                'tx_hash' => $txId,
            ]);

            $mainWallet->decrement('cached_usdt_balance', $totalAmountStr);
            $batch->update(['status' => 'completed', 'completed_at' => now()]);
        });

        Log::info('Fee sweep to treasury completed', LogSanitizer::sanitize([
            'batch_id' => $batch->id,
            'tx_id' => $txId,
            'chain' => $chain,
        ]));
    }

    private function getNonce(string $chain, string $address): ?int
    {
        if (!in_array($chain, ['BEP20', 'ERC20'])) {
            return null;
        }

        return NonceTracker::getNextNonce($address, $chain);
    }
}
