<?php
// app/Services/ExchangeService.php

namespace App\Services;

use App\Models\Conversion;
use App\Models\FeeLedger;
use App\Models\InrPool;
use App\Models\InrPoolLedger;
use App\Models\Merchant;
use App\Models\MerchantExchangeConfig;
use App\Models\MerchantSettlementWallet;
use App\Models\PlatformProfitTracker;
use App\Models\SettlementWalletLedger;
use App\Models\SystemSetting;
use App\Models\TreasuryLedger;
use App\Models\TreasuryWallet;
use App\Models\MainWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ExchangeService
{
    public function __construct(
        private RateService         $rateService,
        private WebhookService      $webhook,
        private NotificationService $notification,
        private \App\Services\AssetLedgerService $assetLedger
    ) {}

    /**
     * Complete a conversion that originated from a ConversionDepositIntent.
     * Preconditions:
     *  - intent->status === 'ready_to_convert'
     *  - intent->sweep_tx_hash is present (proof of on-chain treasury receipt)
     *
     * This method atomically debits the treasury on-chain custody (cached_usdt_balance)
     * and credits the merchant INR balance, records ledger entries, and creates
     * a Conversion record linked to the intent. It is idempotent if the intent
     * already has a conversion_id set.
     */
    public function completeConversionFromIntent(\App\Models\ConversionDepositIntent $intent): \App\Models\Conversion
    {
        // Idempotency: if already converted, return existing conversion
        if ($intent->conversion_id) {
            return \App\Models\Conversion::findOrFail($intent->conversion_id);
        }

        if ($intent->status !== 'ready_to_convert') {
            throw new \LogicException('Conversion intent not ready to convert');
        }

        return DB::transaction(function () use ($intent) {
            $intent = \App\Models\ConversionDepositIntent::whereKey($intent->id)->lockForUpdate()->firstOrFail();

            if ($intent->conversion_id) {
                return \App\Models\Conversion::findOrFail($intent->conversion_id);
            }

            if ($intent->status !== 'ready_to_convert') {
                throw new \LogicException('Conversion intent changed status while locking');
            }

            $merchant = $intent->merchant;
            $fromAmountStr = MoneyService::formatToDecimals($intent->received_amount, $intent->decimals);

            // Obtain pricing preview using existing rate service
            $preview = $this->rateService->calculatePreview($merchant->id, 'usdt_to_inr', $fromAmountStr);
            $config = MerchantExchangeConfig::where('merchant_id', $merchant->id)->first();
            $settlementMode = $config?->usdt_to_inr_settlement_mode ?? 'instant_pay';

            // Reuse same bookkeeping as executeUsdtToInr but debit treasury instead of merchant USDT
            $inrDecimals = 2;
            $netInrStr        = MoneyService::formatToDecimals($preview['net_output'], $inrDecimals);
            $grossInrStr      = MoneyService::formatToDecimals($preview['gross_output'], $inrDecimals);
            $feeAmountStr     = MoneyService::formatToDecimals($preview['fee_amount'], $inrDecimals);
            $effectiveRateStr = MoneyService::formatToDecimals($preview['effective_rate'], 6);
            $midRateStr       = MoneyService::formatToDecimals($preview['mid_rate'], 6);

            // Lock INR pool
            $inrPool = InrPool::lockForUpdate()->firstOrFail();
            if (bccomp(MoneyService::formatToDecimals($inrPool->available_balance, 2), $grossInrStr, 2) < 0) {
                throw new \RuntimeException('Insufficient INR pool liquidity for conversion');
            }

            // Create conversion record
            $conversion = Conversion::create([
                'uuid'                => Str::uuid(),
                'merchant_id'         => $merchant->id,
                'from_currency'       => 'USDT',
                'to_currency'         => 'INR',
                'from_amount'         => $fromAmountStr,
                'to_amount'           => $netInrStr,
                'market_mid_rate'     => $midRateStr,
                'rate_offset'         => $preview['rate_offset'],
                'spread_percentage'   => $preview['spread_pct'],
                'effective_rate'      => $effectiveRateStr,
                'rate_locked_at'      => now(),
                'rate_source'         => $preview['rate_source'],
                'fee_type'            => 'percentage',
                'fee_percentage'      => 0.5,
                'fee_fixed_amount'    => 0,
                'fee_currency'        => 'INR',
                'fee_amount'          => $feeAmountStr,
                'fee_deduct_from'     => 'output',
                'spread_profit_amount'=> MoneyService::formatToDecimals(MoneyService::mul(MoneyService::sub($midRateStr, $effectiveRateStr, 6), $fromAmountStr, 2), 2),
                'status'              => 'processing',
                'two_fa_verified'     => true,
                'two_fa_verified_at'  => now(),
                'payout_mode'         => $settlementMode,
                'payout_status'       => $settlementMode === 'bank_settlement'
                    ? 'pending_settlement'
                    : 'ready_withdrawal',
            ]);

            // Debit treasury cached USDT balance and create TreasuryLedger
            $treasury = TreasuryWallet::where('chain', $intent->chain)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $treasuryBefore = MoneyService::formatToDecimals($treasury->cached_usdt_balance, 6);

            DB::statement(
                'UPDATE treasury_wallets
                 SET cached_usdt_balance = cached_usdt_balance - ?, balance_updated_at = ?
                 WHERE id = ?',
                 [$intent->received_amount, now(), $treasury->id]
            );

            TreasuryLedger::create([
                'treasury_wallet_id' => $treasury->id,
                'chain'              => $intent->chain,
                'entry_type'         => 'debit_conversion_in',
                'amount'             => $intent->received_amount,
                'balance_before'     => $treasuryBefore,
                'balance_after'      => MoneyService::sub($treasuryBefore, $intent->received_amount, 6),
                'reference_type'     => 'conversion_deposit_intent',
                'reference_id'       => $intent->id,
                'tx_hash'            => $intent->sweep_tx_hash,
                'description'        => "Conversion deposit sweep — intent {$intent->uuid}",
                'created_by'         => 'system',
            ]);

            // Credit merchant INR based on settlement mode.
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)->lockForUpdate()->firstOrFail();
            if ($settlementMode === 'bank_settlement') {
                $inrPendingBefore = MoneyService::formatToDecimals($wallet->inr_pending, 2);
                DB::statement(
                    'UPDATE merchant_settlement_wallets
                     SET inr_pending = inr_pending + ?, inr_total_converted = inr_total_converted + ?
                     WHERE merchant_id = ?',
                    [$netInrStr, $netInrStr, $merchant->id]
                );

                SettlementWalletLedger::create([
                    'merchant_id'    => $merchant->id,
                    'currency'       => 'INR',
                    'entry_type'     => 'credit_conversion_in',
                    'amount'         => $netInrStr,
                    'balance_before' => $inrPendingBefore,
                    'balance_after'  => MoneyService::add($inrPendingBefore, $netInrStr, 2),
                    'reference_type' => 'conversion',
                    'reference_id'   => $conversion->id,
                    'reference_uuid' => $conversion->uuid,
                    'description'    => "INR conversion pending bank settlement",
                    'created_by'     => 'system',
                ]);
            } else {
                $inrBefore = MoneyService::formatToDecimals($wallet->inr_available, 2);
                DB::statement(
                    'UPDATE merchant_settlement_wallets
                     SET inr_available = inr_available + ?, inr_total_received = inr_total_received + ?, inr_total_converted = inr_total_converted + ?
                     WHERE merchant_id = ?',
                    [$netInrStr, $netInrStr, $netInrStr, $merchant->id]
                );

                SettlementWalletLedger::create([
                    'merchant_id'    => $merchant->id,
                    'currency'       => 'INR',
                    'entry_type'     => 'credit_conversion_in',
                    'amount'         => $netInrStr,
                    'balance_before' => $inrBefore,
                    'balance_after'  => MoneyService::add($inrBefore, $netInrStr, 2),
                    'reference_type' => 'conversion',
                    'reference_id'   => $conversion->id,
                    'reference_uuid' => $conversion->uuid,
                    'description'    => "INR credited from conversion deposit",
                    'created_by'     => 'system',
                ]);
            }

            // INR pool debit + fee credit (reuse existing helper)
            $this->processInrPoolForConversion($inrPool, $grossInrStr, $feeAmountStr, $conversion, $merchant->id);

            // Fees
            $this->recordConversionFee($conversion, $feeAmountStr, 'INR', $conversion->spread_profit_amount ?? '0', $merchant->id, null, 'inr_pool');

            // Finalize conversion and update intent
            $conversion->update(['status' => 'completed', 'completed_at' => now()]);
            $intent->update(['status' => 'converted', 'conversion_id' => $conversion->id, 'converted_at' => now()]);

            return $conversion;
        });
    }
    // ═══════════════════════════════════════════════════════════
    // CONVERT — Main Entry Point
    // ═══════════════════════════════════════════════════════════
    
    public function convert(
        Merchant $merchant,
        string   $direction,
        string   $fromAmount
    ): Conversion {
        $supportedDirections = \App\Models\MerchantExchangeConfig::SUPPORTED_DIRECTIONS;

        if (!in_array($direction, $supportedDirections)) {
            throw new \InvalidArgumentException("Unsupported direction: {$direction}");
        }

        $accountType = strtolower((string) $merchant->account_type);
        if ($accountType === 'usdt' && $direction !== 'usdt_to_inr') {
            throw new \InvalidArgumentException('USDT merchants can only convert USDT to INR.');
        }
        if ($accountType === 'inr' && $direction !== 'inr_to_usdt') {
            throw new \InvalidArgumentException('INR merchants can only convert INR to USDT.');
        }

        $config    = MerchantExchangeConfig::where('merchant_id', $merchant->id)->first();
        $dirConfig = $config?->getConfigFor($direction);

        if (!($dirConfig['enabled'] ?? true)) {
            throw new \InvalidArgumentException(
                "This conversion direction is currently disabled for your account"
            );
        }

        $fromCurrency  = $this->getFromCurrency($direction);
        $decimals      = $this->getDecimals($fromCurrency);
        $fromAmountStr = MoneyService::formatToDecimals($fromAmount, $decimals);

        $minAmount = MoneyService::formatToDecimals(
            (string) ($dirConfig['min_amount'] ?? $this->getDefaultMinAmount($direction)),
            $decimals
        );

        if (bccomp($fromAmountStr, $minAmount, $decimals) < 0) {
            throw new \InvalidArgumentException(
                "Minimum conversion is {$minAmount} {$fromCurrency}"
            );
        }

        $preview = $this->rateService->calculatePreview(
            $merchant->id, $direction, $fromAmountStr
        );
        if ($direction === 'usdt_to_inr') {
            $preview['settlement_mode'] = $dirConfig['settlement_mode'] ?? 'instant_pay';
        }

        return match (true) {
            $direction === 'usdt_to_inr'
                => $this->executeUsdtToInr($merchant, $fromAmountStr, $preview),

            $direction === 'inr_to_usdt'
                => $this->executeInrToUsdt($merchant, $fromAmountStr, $preview),

            default => throw new \InvalidArgumentException("Unsupported direction: {$direction}"),
        };
    }

    // ═══════════════════════════════════════════════════════════
    // USDT → INR
    // ═══════════════════════════════════════════════════════════

    private function executeUsdtToInr(
        Merchant $merchant,
        string   $fromAmountStr,
        array    $preview
    ): Conversion {
        $usdtDecimals = 6;
        $inrDecimals  = 2;
        $rateDecimals = 6;

        $netInrStr        = MoneyService::formatToDecimals($preview['net_output'], $inrDecimals);
        $grossInrStr      = MoneyService::formatToDecimals($preview['gross_output'], $inrDecimals);
        $feeAmountStr     = MoneyService::formatToDecimals($preview['fee_amount'], $inrDecimals);
        $effectiveRateStr = MoneyService::formatToDecimals($preview['effective_rate'], $rateDecimals);
        $midRateStr       = MoneyService::formatToDecimals($preview['mid_rate'], $rateDecimals);

        $rateDiff        = MoneyService::sub($midRateStr, $effectiveRateStr, $rateDecimals);
        $spreadProfitStr = MoneyService::formatToDecimals(
            MoneyService::mul($rateDiff, $fromAmountStr, $inrDecimals),
            $inrDecimals
        );

        return DB::transaction(function () use (
            $merchant,
            $fromAmountStr, $netInrStr, $grossInrStr,
            $feeAmountStr, $effectiveRateStr, $midRateStr,
            $spreadProfitStr, $preview
        ) {
            // Check INR pool liquidity
            $inrPool = InrPool::lockForUpdate()->firstOrFail();
            if (bccomp(
                MoneyService::formatToDecimals($inrPool->available_balance, 2),
                $grossInrStr, 2
            ) < 0) {
                throw new \RuntimeException(
                    'Conversion temporarily unavailable. Please try again later or contact support.'
                );
            }

            // Check merchant USDT balance
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()->firstOrFail();

            if (!$wallet->hasAvailableBalance('USDT', $fromAmountStr)) {
                throw new \InvalidArgumentException(
                    "Insufficient USDT balance. Available: {$wallet->getAvailable('USDT')}"
                );
            }

            $conversion = Conversion::create([
                'uuid'                => Str::uuid(),
                'merchant_id'         => $merchant->id,
                'from_currency'       => 'USDT',
                'to_currency'         => 'INR',
                'from_amount'         => $fromAmountStr,
                'to_amount'           => $netInrStr,
                'market_mid_rate'     => $midRateStr,
                'rate_offset'         => $preview['rate_offset'],
                'spread_percentage'   => $preview['spread_pct'],
                'effective_rate'      => $effectiveRateStr,
                'rate_locked_at'      => now(),
                'rate_source'         => $preview['rate_source'],
                'fee_type'            => 'percentage',
                'fee_percentage'      => 0.5,
                'fee_fixed_amount'    => 0,
                'fee_currency'        => 'INR',
                'fee_amount'          => $feeAmountStr,
                'fee_deduct_from'     => 'output',
                'spread_profit_amount'=> $spreadProfitStr,
                'status'              => 'processing',
                'two_fa_verified'     => true,
                'two_fa_verified_at'  => now(),
                'payout_mode'         => $preview['settlement_mode'] ?? 'instant_pay',
                'payout_status'       => ($preview['settlement_mode'] ?? 'instant_pay') === 'bank_settlement'
                    ? 'pending_settlement'
                    : 'ready_withdrawal',
            ]);

            // Debit USDT
            $usdtBefore = MoneyService::formatToDecimals($wallet->usdt_available, 6);
            DB::statement(
                'UPDATE merchant_settlement_wallets
                SET usdt_available = usdt_available - ?,
                    usdt_total_converted = usdt_total_converted + ?
                WHERE merchant_id = ?',
                [$fromAmountStr, $fromAmountStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => 'USDT',
                'entry_type'     => 'debit_conversion_out',
                'amount'         => $fromAmountStr,
                'balance_before' => $usdtBefore,
                'balance_after'  => MoneyService::sub($usdtBefore, $fromAmountStr, 6),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "USDT→INR at ₹{$effectiveRateStr}/USDT",
                'created_by'     => 'system',
            ]);

            // Credit INR based on settlement mode for USDT merchants:
            // - instant_pay: credit available (merchant can request INR withdrawal placeholder)
            // - bank_settlement: keep in pending until admin marks external settlement as paid
            $wallet->refresh();
            $settlementMode = $preview['settlement_mode'] ?? 'instant_pay';
            if ($settlementMode === 'bank_settlement') {
                $inrPendingBefore = MoneyService::formatToDecimals($wallet->inr_pending, 2);
                DB::statement(
                    'UPDATE merchant_settlement_wallets
                    SET inr_pending = inr_pending + ?,
                        inr_total_converted = inr_total_converted + ?
                    WHERE merchant_id = ?',
                    [$netInrStr, $netInrStr, $merchant->id]
                );

                SettlementWalletLedger::create([
                    'merchant_id'    => $merchant->id,
                    'currency'       => 'INR',
                    'entry_type'     => 'credit_conversion_in',
                    'amount'         => $netInrStr,
                    'balance_before' => $inrPendingBefore,
                    'balance_after'  => MoneyService::add($inrPendingBefore, $netInrStr, 2),
                    'reference_type' => 'conversion',
                    'reference_id'   => $conversion->id,
                    'reference_uuid' => $conversion->uuid,
                    'description'    => "INR conversion pending bank settlement",
                    'created_by'     => 'system',
                ]);
            } else {
                $inrBefore = MoneyService::formatToDecimals($wallet->inr_available, 2);
                DB::statement(
                    'UPDATE merchant_settlement_wallets
                    SET inr_available = inr_available + ?,
                        inr_total_received = inr_total_received + ?,
                        inr_total_converted = inr_total_converted + ?
                    WHERE merchant_id = ?',
                    [$netInrStr, $netInrStr, $netInrStr, $merchant->id]
                );

                SettlementWalletLedger::create([
                    'merchant_id'    => $merchant->id,
                    'currency'       => 'INR',
                    'entry_type'     => 'credit_conversion_in',
                    'amount'         => $netInrStr,
                    'balance_before' => $inrBefore,
                    'balance_after'  => MoneyService::add($inrBefore, $netInrStr, 2),
                    'reference_type' => 'conversion',
                    'reference_id'   => $conversion->id,
                    'reference_uuid' => $conversion->uuid,
                    'description'    => "INR received from USDT→INR",
                    'created_by'     => 'system',
                ]);
            }

            // INR pool debit + fee credit
            $this->processInrPoolForConversion($inrPool, $grossInrStr, $feeAmountStr, $conversion, $merchant->id);

            // Fees
            $this->recordConversionFee($conversion, $feeAmountStr, 'INR', $spreadProfitStr, $merchant->id, null, 'inr_pool');

            $conversion->update(['status' => 'completed', 'completed_at' => now()]);
            return $conversion;
        });
    }

    // ═══════════════════════════════════════════════════════════
    // INR → USDT
    // ═══════════════════════════════════════════════════════════

    private function executeInrToUsdt(
        Merchant $merchant,
        string   $fromAmountStr,
        array    $preview
    ): Conversion {
        $inrDecimals  = 2;
        $usdtDecimals = 6;
        $rateDecimals = 6;

        $netUsdtStr       = MoneyService::formatToDecimals($preview['net_output'], $usdtDecimals);
        $grossUsdtStr     = MoneyService::formatToDecimals($preview['gross_output'], $usdtDecimals);
        $feeAmountStr     = MoneyService::formatToDecimals($preview['fee_amount'], $usdtDecimals);
        $effectiveRateStr = MoneyService::formatToDecimals($preview['effective_rate'], $rateDecimals);
        $midRateStr       = MoneyService::formatToDecimals($preview['mid_rate'], $rateDecimals);

        $rateDiff        = MoneyService::sub($effectiveRateStr, $midRateStr, $rateDecimals);
        $spreadProfitStr = MoneyService::formatToDecimals(
            MoneyService::mul($rateDiff, $netUsdtStr, $inrDecimals),
            $inrDecimals
        );

        return DB::transaction(function () use (
            $merchant, $fromAmountStr,
            $netUsdtStr, $grossUsdtStr, $feeAmountStr,
            $effectiveRateStr, $midRateStr, $spreadProfitStr, $preview
        ) {
            // Check merchant INR balance
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()->firstOrFail();

            if (!$wallet->hasAvailableBalance('INR', $fromAmountStr)) {
                throw new \InvalidArgumentException(
                    "Insufficient INR balance. Available: ₹{$wallet->getAvailable('INR')}"
                );
            }

            // Get treasury inside TX (lockForUpdate)
            [$treasuryWallet, $chain] = $this->getTreasuryForPayout($grossUsdtStr);

            $conversion = Conversion::create([
                'uuid'                => Str::uuid(),
                'merchant_id'         => $merchant->id,
                'from_currency'       => 'INR',
                'to_currency'         => 'USDT',
                'from_amount'         => $fromAmountStr,
                'to_amount'           => $netUsdtStr,
                'market_mid_rate'     => $midRateStr,
                'rate_offset'         => $preview['rate_offset'],
                'spread_percentage'   => $preview['spread_pct'],
                'effective_rate'      => $effectiveRateStr,
                'rate_locked_at'      => now(),
                'rate_source'         => $preview['rate_source'],
                'fee_type'            => 'percentage',
                'fee_percentage'      => 0.5,
                'fee_fixed_amount'    => 0,
                'fee_currency'        => 'USDT',
                'fee_amount'          => $feeAmountStr,
                'fee_deduct_from'     => 'output',
                'spread_profit_amount'=> $spreadProfitStr,
                'status'              => 'processing',
                'two_fa_verified'     => true,
                'two_fa_verified_at'  => now(),
                'payout_mode'         => 'onchain_withdrawal',
                'payout_status'       => 'processing',
            ]);

            // Debit INR
            $inrBefore = MoneyService::formatToDecimals($wallet->inr_available, 2);
            DB::statement(
                'UPDATE merchant_settlement_wallets
                SET inr_available = inr_available - ?,
                    inr_total_converted = inr_total_converted + ?
                WHERE merchant_id = ?',
                [$fromAmountStr, $fromAmountStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => 'INR',
                'entry_type'     => 'debit_conversion_out',
                'amount'         => $fromAmountStr,
                'balance_before' => $inrBefore,
                'balance_after'  => MoneyService::sub($inrBefore, $fromAmountStr, 2),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "INR→USDT at ₹{$effectiveRateStr}/USDT",
                'created_by'     => 'system',
            ]);

            // Instead of crediting merchant immediately, create an on-chain treasury payout.
            // Create BlockchainTransaction placeholder and call Tatum to initiate a treasury payout.
            $treasuryWallet = $treasuryWallet; // already obtained above

            $btx = \App\Models\BlockchainTransaction::create([
                'uuid' => (string) Str::uuid(),
                'conversion_id' => $conversion->id,
                'merchant_id' => $merchant->id,
                'tx_type' => 'treasury_payout',
                'chain' => $chain,
                'token' => 'USDT',
                'from_address' => $treasuryWallet->address,
            'to_address' => null,
                'amount' => $grossUsdtStr,
                'status' => 'broadcasting',
            ]);

            try {
            // Determine main wallet recipient for the payout
            $mainWallet = MainWallet::getLeastLoaded($chain);
            $tatum = app(\App\Services\TatumService::class);

            // Optionally estimate fee (best-effort)
            $fee = [];
            try {
                $fee = $tatum->estimateEvmTokenFee($chain, $treasuryWallet->address, $mainWallet->address, $grossUsdtStr);
            } catch (\Throwable $ignore) { /* fallback to empty fee */ }

            $signatureId = $treasuryWallet->tatum_signature_id;

            // Initiate on-chain transfer from treasury -> main wallet
            $kmsRef = $tatum->sendUsdt($chain, $mainWallet->address, $grossUsdtStr, $signatureId, null, null, $fee);

            // Update blockchain tx with kms ref
            $btx->update(['kms_tx_ref' => $kmsRef]);

            // Reserve treasury cached balance immediately (reflect reserved funds)
            $treasuryBefore = MoneyService::formatToDecimals($treasuryWallet->cached_usdt_balance, 6);
            DB::statement(
                'UPDATE treasury_wallets
                 SET cached_usdt_balance = cached_usdt_balance - ?, balance_updated_at = ?
                 WHERE id = ?',
                [$grossUsdtStr, now(), $treasuryWallet->id]
            );

            TreasuryLedger::create([
                'treasury_wallet_id' => $treasuryWallet->id,
                'chain'              => $chain,
                'entry_type'         => 'reserved_inr_to_usdt_payout',
                'amount'             => $grossUsdtStr,
                'balance_before'     => $treasuryBefore,
                'balance_after'      => MoneyService::sub($treasuryBefore, $grossUsdtStr, 6),
                'reference_type'     => 'conversion',
                'reference_id'       => $conversion->id,
                'description'        => "Reserved treasury for INR→USDT payout for merchant #{$merchant->id}",
                'created_by'         => 'system',
            ]);

            // Dispatch poller to resolve KMS -> txHash and confirm; poller will finalize conversion and credit merchant
            \App\Jobs\PollTreasuryPayoutKmsAndConfirm::dispatch($kmsRef, $conversion->id, $treasuryWallet->id, $mainWallet->id, $chain, $grossUsdtStr, $netUsdtStr, $merchant->id)->onQueue('payouts');

            } catch (\Throwable $e) {
            // Rollback conversion and throw
            $btx->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
            throw $e;
            }

            // Credit INR pool
            $inrPool    = InrPool::lockForUpdate()->firstOrFail();
            $poolBefore = MoneyService::formatToDecimals($inrPool->available_balance, 2);
            DB::statement(
                'UPDATE inr_pool
                SET available_balance = available_balance + ?,
                    total_credited = total_credited + ?
                WHERE id = ?',
                [$fromAmountStr, $fromAmountStr, $inrPool->id]
            );

            InrPoolLedger::create([
                'entry_type'     => 'credit_inr_to_usdt_conv',
                'amount'         => $fromAmountStr,
                'balance_before' => $poolBefore,
                'balance_after'  => MoneyService::add($poolBefore, $fromAmountStr, 2),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'merchant_id'    => $merchant->id,
                'description'    => "Platform received INR from INR→USDT",
                'created_by'     => 'system',
            ]);

            // Fees
            $this->recordConversionFee($conversion, $feeAmountStr, 'USDT', $spreadProfitStr, $merchant->id, $treasuryWallet->id, 'treasury_wallet', $chain);

            // Alert if treasury low
            $treasuryWallet->refresh();
            if ($treasuryWallet->isBalanceLow()) {
                app(NotificationService::class)->alertAdmin(
                    "Treasury Wallet Low — {$chain}",
                    "Treasury {$chain} is low after INR→USDT conversion.\n" .
                    "Balance: {$treasuryWallet->cached_usdt_balance} USDT\n" .
                    "Threshold: {$treasuryWallet->low_balance_alert_usdt} USDT"
                );
            }

            $conversion->update(['status' => 'completed', 'completed_at' => now()]);
            return $conversion;
        });
    }

    // ═══════════════════════════════════════════════════════════
    // INR → NATIVE COIN (BNB/TRX/ETH)
    // ═══════════════════════════════════════════════════════════

    private function executeInrToNative(
        Merchant $merchant,
        string   $direction,
        string   $fromAmountStr,
        array    $preview
    ): Conversion {
        $toCurrency   = strtoupper(substr($direction, 7)); // BNB, TRX, ETH
        $toDecimals   = $this->getDecimals($toCurrency);
        $fromDecimals = 2; // INR
        $chain        = $this->getChainForNative($toCurrency);

        $netNativeStr     = MoneyService::formatToDecimals($preview['net_output'], $toDecimals);
        $grossNativeStr   = MoneyService::formatToDecimals($preview['gross_output'], $toDecimals);
        $feeAmountStr     = MoneyService::formatToDecimals($preview['fee_amount'], $this->getDecimals($preview['fee_currency']));
        $feeCurrency      = $preview['fee_currency'];
        $feeFrom          = $preview['fee_deduct_from'];
        $effectiveRateStr = MoneyService::formatToDecimals($preview['effective_rate'], 6);
        $midRateStr       = MoneyService::formatToDecimals($preview['mid_rate'], 6);
        $usdPriceStr      = MoneyService::formatToDecimals($preview['usd_price'] ?? '0', 6);

        $inrDebitStr = $fromAmountStr;

        $rateDiff        = MoneyService::sub($effectiveRateStr, $midRateStr, 6);
        $spreadProfitStr = MoneyService::formatToDecimals(
            MoneyService::mul($rateDiff, $grossNativeStr, $fromDecimals),
            $fromDecimals
        );

        return DB::transaction(function () use (
            $merchant, $direction, $fromAmountStr,
            $inrDebitStr, $netNativeStr, $grossNativeStr,
            $feeAmountStr, $feeCurrency, $feeFrom,
            $effectiveRateStr, $midRateStr, $usdPriceStr,
            $spreadProfitStr, $toCurrency, $toDecimals,
            $fromDecimals, $chain, $preview
        ) {
            // Check merchant INR balance
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()->firstOrFail();

            if (!$wallet->hasAvailableBalance('INR', $inrDebitStr)) {
                throw new \InvalidArgumentException(
                    "Insufficient INR balance. Available: ₹{$wallet->getAvailable('INR')}"
                );
            }

            // Check + lock main wallet with sufficient native inventory
            $mainWallet = $this->getMainWalletWithNativeInventory($chain, $toCurrency, $grossNativeStr);

            $conversion = Conversion::create([
                'uuid'                => Str::uuid(),
                'merchant_id'         => $merchant->id,
                'from_currency'       => 'INR',
                'to_currency'         => $toCurrency,
                'from_amount'         => $fromAmountStr,
                'to_amount'           => $netNativeStr,
                'market_mid_rate'     => $midRateStr,
                'rate_offset'         => $preview['rate_offset'],
                'spread_percentage'   => $preview['spread_pct'],
                'effective_rate'      => $effectiveRateStr,
                'rate_locked_at'      => now(),
                'rate_source'         => $preview['rate_source'],
                'fee_type'            => 'percentage',
                'fee_percentage'      => 0.5,
                'fee_fixed_amount'    => 0,
                'fee_currency'        => $feeCurrency,
                'fee_amount'          => $feeAmountStr,
                'fee_deduct_from'     => $feeFrom,
                'spread_profit_amount'=> $spreadProfitStr,
                'status'              => 'processing',
                'two_fa_verified'     => true,
                'two_fa_verified_at'  => now(),
            ]);

            // ── 1. Debit full INR from merchant ───────────────────
            $inrBefore = MoneyService::formatToDecimals($wallet->inr_available, $fromDecimals);
            DB::statement(
                'UPDATE merchant_settlement_wallets
                SET inr_available = inr_available - ?,
                    inr_total_converted = inr_total_converted + ?
                WHERE merchant_id = ?',
                [$inrDebitStr, $inrDebitStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => 'INR',
                'entry_type'     => 'debit_conversion_out',
                'amount'         => $inrDebitStr,
                'balance_before' => $inrBefore,
                'balance_after'  => MoneyService::sub($inrBefore, $inrDebitStr, $fromDecimals),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "INR→{$toCurrency} at ₹{$effectiveRateStr}/{$toCurrency} (USD: \${$usdPriceStr})",
                'created_by'     => 'system',
            ]);

            // ── 2. Credit native coin to merchant ─────────────────
            $wallet->refresh();
            $nativeCurrencyLower = strtolower($toCurrency);
            $nativeAvailField    = "{$nativeCurrencyLower}_available";
            $nativeRecvField     = "{$nativeCurrencyLower}_total_received";
            $nativeConvField     = "{$nativeCurrencyLower}_total_converted";

            $nativeBefore = MoneyService::formatToDecimals($wallet->$nativeAvailField ?? '0', $toDecimals);

            DB::statement(
                "UPDATE merchant_settlement_wallets
                SET {$nativeAvailField} = {$nativeAvailField} + ?,
                    {$nativeRecvField}  = {$nativeRecvField}  + ?,
                    {$nativeConvField}  = {$nativeConvField}  + ?
                WHERE merchant_id = ?",
                [$netNativeStr, $netNativeStr, $netNativeStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => $toCurrency,
                'entry_type'     => 'credit_conversion_in',
                'amount'         => $netNativeStr,
                'balance_before' => $nativeBefore,
                'balance_after'  => MoneyService::add($nativeBefore, $netNativeStr, $toDecimals),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "{$toCurrency} received from INR→{$toCurrency}",
                'created_by'     => 'system',
            ]);

            // ── 3. Debit platform's native coin inventory ─────────
            $cachedNativeField = 'cached_' . strtolower($toCurrency) . '_balance';
            DB::statement(
                "UPDATE main_wallets
                SET {$cachedNativeField} = {$cachedNativeField} - ?
                WHERE id = ?",
                [$grossNativeStr, $mainWallet->id]
            );

            // ── 4. INR goes to INR pool (platform keeps it) ───────
            $inrPool    = InrPool::lockForUpdate()->firstOrFail();
            $poolBefore = MoneyService::formatToDecimals($inrPool->available_balance, $fromDecimals);

            DB::statement(
                'UPDATE inr_pool
                SET available_balance = available_balance + ?,
                    total_credited = total_credited + ?
                WHERE id = ?',
                [$inrDebitStr, $inrDebitStr, $inrPool->id]
            );

            InrPoolLedger::create([
                'entry_type'     => 'credit_inr_to_usdt_conv',
                'amount'         => $inrDebitStr,
                'balance_before' => $poolBefore,
                'balance_after'  => MoneyService::add($poolBefore, $inrDebitStr, $fromDecimals),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'merchant_id'    => $merchant->id,
                'description'    => "Platform received INR from INR→{$toCurrency}",
                'created_by'     => 'system',
            ]);

            // ── 5. Record fees ────────────────────────────────────
            $this->recordConversionFee(
                $conversion,
                $feeAmountStr,
                $feeCurrency,
                $spreadProfitStr,
                $merchant->id,
                null,
                'inr_pool',
                null
            );

            $conversion->update(['status' => 'completed', 'completed_at' => now()]);

            Log::info("INR→{$toCurrency} conversion completed", [
                'merchant_id'    => $merchant->id,
                'inr_amount'     => $inrDebitStr,
                'native_amount'  => $netNativeStr,
                'currency'       => $toCurrency,
                'effective_rate' => $effectiveRateStr,
                'usd_price'      => $usdPriceStr,
            ]);

            return $conversion;
        });
    }

    // ═══════════════════════════════════════════════════════════
    // NATIVE COIN → INR
    // ═══════════════════════════════════════════════════════════

    private function executeNativeToInr(
        Merchant $merchant,
        string   $direction,
        string   $fromAmountStr,
        array    $preview
    ): Conversion {
        $fromCurrency = strtoupper(explode('_', $direction)[0]); // BNB, TRX, ETH
        $fromDecimals = $this->getDecimals($fromCurrency);
        $inrDecimals  = 2;

        $netInrStr        = MoneyService::formatToDecimals($preview['net_output'], $inrDecimals);
        $grossInrStr      = MoneyService::formatToDecimals($preview['gross_output'], $inrDecimals);
        $feeAmountStr     = MoneyService::formatToDecimals($preview['fee_amount'], $inrDecimals);
        $effectiveRateStr = MoneyService::formatToDecimals($preview['effective_rate'], 6);
        $midRateStr       = MoneyService::formatToDecimals($preview['mid_rate'], 6);
        $usdPriceStr      = MoneyService::formatToDecimals($preview['usd_price'] ?? '0', 6);

        $rateDiff        = MoneyService::sub($midRateStr, $effectiveRateStr, 6);
        $spreadProfitStr = MoneyService::formatToDecimals(
            MoneyService::mul($rateDiff, $fromAmountStr, $inrDecimals),
            $inrDecimals
        );

        return DB::transaction(function () use (
            $merchant, $fromCurrency, $fromDecimals,
            $fromAmountStr, $netInrStr, $grossInrStr, $feeAmountStr,
            $effectiveRateStr, $midRateStr, $usdPriceStr,
            $spreadProfitStr, $preview, $direction
        ) {
            // Check INR pool liquidity
            $inrPool = InrPool::lockForUpdate()->firstOrFail();
            if (bccomp(
                MoneyService::formatToDecimals($inrPool->available_balance, 2),
                $grossInrStr, 2
            ) < 0) {
                throw new \RuntimeException(
                    'Conversion temporarily unavailable. Please try again later or contact support.'
                );
            }

            // Check merchant native coin balance
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()->firstOrFail();

            if (!$wallet->hasAvailableBalance($fromCurrency, $fromAmountStr)) {
                throw new \InvalidArgumentException(
                    "Insufficient {$fromCurrency} balance. " .
                    "Available: {$wallet->getAvailable($fromCurrency)}"
                );
            }

            $conversion = Conversion::create([
                'uuid'                => Str::uuid(),
                'merchant_id'         => $merchant->id,
                'from_currency'       => $fromCurrency,
                'to_currency'         => 'INR',
                'from_amount'         => $fromAmountStr,
                'to_amount'           => $netInrStr,
                'market_mid_rate'     => $midRateStr,
                'rate_offset'         => $preview['rate_offset'],
                'spread_percentage'   => $preview['spread_pct'],
                'effective_rate'      => $effectiveRateStr,
                'rate_locked_at'      => now(),
                'rate_source'         => $preview['rate_source'],
                'fee_type'            => 'percentage',
                'fee_percentage'      => 0.5,
                'fee_fixed_amount'    => 0,
                'fee_currency'        => 'INR',
                'fee_amount'          => $feeAmountStr,
                'fee_deduct_from'     => 'output',
                'spread_profit_amount'=> $spreadProfitStr,
                'status'              => 'processing',
                'two_fa_verified'     => true,
                'two_fa_verified_at'  => now(),
            ]);

            // ── 1. Debit native coin from merchant ────────────
            $nativeCurrencyLower = strtolower($fromCurrency);
            $nativeAvailField    = "{$nativeCurrencyLower}_available";
            $nativeConvField     = "{$nativeCurrencyLower}_total_converted";

            $nativeBefore = MoneyService::formatToDecimals($wallet->$nativeAvailField, $fromDecimals);

            DB::statement(
                "UPDATE merchant_settlement_wallets
                SET {$nativeAvailField} = {$nativeAvailField} - ?,
                    {$nativeConvField}  = {$nativeConvField}  + ?
                WHERE merchant_id = ?",
                [$fromAmountStr, $fromAmountStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => $fromCurrency,
                'entry_type'     => 'debit_conversion_out',
                'amount'         => $fromAmountStr,
                'balance_before' => $nativeBefore,
                'balance_after'  => MoneyService::sub($nativeBefore, $fromAmountStr, $fromDecimals),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "{$fromCurrency}→INR at ₹{$effectiveRateStr}/{$fromCurrency} (USD: \${$usdPriceStr})",
                'created_by'     => 'system',
            ]);

            // ── 2. Credit INR to merchant ─────────────────────
            $wallet->refresh();
            $inrBefore = MoneyService::formatToDecimals($wallet->inr_available, 2);

            DB::statement(
                'UPDATE merchant_settlement_wallets
                SET inr_available = inr_available + ?,
                    inr_total_received = inr_total_received + ?,
                    inr_total_converted = inr_total_converted + ?
                WHERE merchant_id = ?',
                [$netInrStr, $netInrStr, $netInrStr, $merchant->id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => 'INR',
                'entry_type'     => 'credit_conversion_in',
                'amount'         => $netInrStr,
                'balance_before' => $inrBefore,
                'balance_after'  => MoneyService::add($inrBefore, $netInrStr, 2),
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'reference_uuid' => $conversion->uuid,
                'description'    => "INR received from {$fromCurrency}→INR",
                'created_by'     => 'system',
            ]);

            // ── 3. INR pool: debit gross, credit fee ──────────
            $this->processInrPoolForConversion(
                $inrPool, $grossInrStr, $feeAmountStr, $conversion, $merchant->id
            );

            // ── 4. Record platform fees ───────────────────────
            $this->recordConversionFee(
                $conversion, $feeAmountStr, 'INR', $spreadProfitStr,
                $merchant->id, null, 'inr_pool'
            );

            $conversion->update(['status' => 'completed', 'completed_at' => now()]);

            Log::info("{$fromCurrency}→INR conversion completed", [
                'merchant_id'    => $merchant->id,
                'from_amount'    => $fromAmountStr,
                'from_currency'  => $fromCurrency,
                'net_inr'        => $netInrStr,
                'usd_price'      => $usdPriceStr,
                'effective_rate' => $effectiveRateStr,
            ]);

            return $conversion;
        });
    }

    // ─── Check Native Coin Inventory ─────────────────────────

    /**
     * Verify platform has enough native coin in main wallets to fulfill payout.
     * Uses cached balance — no on-chain check (for speed).
     */
    private function checkNativeInventory(
        string $chain,
        string $currency,
        string $required
    ): void {
        $cachedField = 'cached_' . strtolower($currency) . '_balance';
        $decimals    = $this->getDecimals($currency);

        $totalAvailable = MainWallet::where('chain', $chain)
            ->where('status', 'active')
            ->sum($cachedField);

        $totalStr = MoneyService::formatToDecimals((string) $totalAvailable, $decimals);

        if (MoneyService::compare($totalStr, $required, $decimals) < 0) {
            throw new \RuntimeException(
                // "Conversion temporarily unavailable ({$currency} inventory insufficient). " .
                'Conversion temporarily unavailable. Please try again later or contact support.'.
                "Please try again later or contact support."
            );
        }
    }

    /**
     * Get the main wallet with the most native coin to debit from.
     */
    private function getMainWalletWithNativeInventory(
        string $chain,
        string $currency,
        string $required
    ): \App\Models\MainWallet {
        $cachedField = 'cached_' . strtolower($currency) . '_balance';
        $decimals    = $this->getDecimals($currency);

        $wallet = MainWallet::where('chain', $chain)
            ->where('status', 'active')
            ->whereRaw("{$cachedField} >= ?", [$required])
            ->orderByDesc($cachedField)
            ->lockForUpdate()
            ->first();

        if (!$wallet) {
            throw new \RuntimeException(
                "Conversion temporarily unavailable for {$currency}. Please try again later."
            );
        }

        return $wallet;
    }

    private function getChainForNative(string $currency): string
    {
        return match (strtoupper($currency)) {
            'BNB' => 'BEP20',
            'TRX' => 'TRC20',
            'ETH' => 'ERC20',
            default => throw new \InvalidArgumentException("Unknown currency: {$currency}"),
        };
    }

    // ═══════════════════════════════════════════════════════════
    // SHARED HELPERS
    // ═══════════════════════════════════════════════════════════

    /**
     * Process INR pool for any → INR conversion.
     * Pool pays out grossInr, retains feeAmount.
     */
    private function processInrPoolForConversion(
        InrPool    $inrPool,
        string     $grossInrStr,
        string     $feeAmountStr,
        Conversion $conversion,
        int        $merchantId
    ): void {
        $poolBefore = MoneyService::formatToDecimals($inrPool->available_balance, 2);

        // Debit gross from pool
        DB::statement(
            'UPDATE inr_pool
             SET available_balance = available_balance - ?,
                 total_debited = total_debited + ?
             WHERE id = ?',
            [$grossInrStr, $grossInrStr, $inrPool->id]
        );

        InrPoolLedger::create([
            'entry_type'     => 'debit_usdt_to_inr_payout',
            'amount'         => $grossInrStr,
            'balance_before' => $poolBefore,
            'balance_after'  => MoneyService::sub($poolBefore, $grossInrStr, 2),
            'reference_type' => 'conversion',
            'reference_id'   => $conversion->id,
            'merchant_id'    => $merchantId,
            'description'    => "Conversion payout to merchant #{$merchantId}",
            'created_by'     => 'system',
        ]);

        // Credit fee back to pool
        $inrPool->refresh();
        $poolAfterDebit = MoneyService::formatToDecimals($inrPool->available_balance, 2);

        DB::statement(
            'UPDATE inr_pool SET available_balance = available_balance + ? WHERE id = ?',
            [$feeAmountStr, $inrPool->id]
        );

        InrPoolLedger::create([
            'entry_type'     => 'credit_conversion_fee_inr',
            'amount'         => $feeAmountStr,
            'balance_before' => $poolAfterDebit,
            'balance_after'  => MoneyService::add($poolAfterDebit, $feeAmountStr, 2),
            'reference_type' => 'conversion',
            'reference_id'   => $conversion->id,
            'merchant_id'    => $merchantId,
            'description'    => "Conversion fee retained in INR pool",
            'created_by'     => 'system',
        ]);
    }

    /**
     * Record fee + spread profit in FeeLedger + PlatformProfitTracker.
     */
    private function recordConversionFee(
        Conversion $conversion,
        string     $feeAmountStr,
        string     $feeCurrency,
        string     $spreadProfitStr,
        int        $merchantId,
        ?int       $treasuryWalletId,
        string     $physicalLocation,
        ?string    $chain = null
    ): void {
        $feeType = $feeCurrency === 'INR'
            ? 'conversion_fee_inr'
            : 'conversion_fee_usdt';

        FeeLedger::create([
            'uuid'           => Str::uuid(),
            'fee_type'       => $feeType,
            'currency'       => $feeCurrency,
            'amount'         => $feeAmountStr,
            'reference_type' => 'conversion',
            'reference_id'   => $conversion->id,
            'merchant_id'    => $merchantId,
        ]);

        PlatformProfitTracker::create([
            'uuid'               => Str::uuid(),
            'service_type'       => 'exchange',
            'profit_type'        => 'conversion_fee',
            'currency'           => $feeCurrency,
            'amount'             => $feeAmountStr,
            'merchant_id'        => $merchantId,
            'reference_type'     => 'conversion',
            'reference_id'       => $conversion->id,
            'physical_location'  => $physicalLocation,
            'treasury_wallet_id' => $treasuryWalletId,
            'chain'              => $chain,
        ]);

        if (bccomp($spreadProfitStr, '0', 2) > 0) {
            FeeLedger::create([
                'uuid'           => Str::uuid(),
                'fee_type'       => 'conversion_spread_profit',
                'currency'       => $feeCurrency,
                'amount'         => $spreadProfitStr,
                'reference_type' => 'conversion',
                'reference_id'   => $conversion->id,
                'merchant_id'    => $merchantId,
            ]);

            PlatformProfitTracker::create([
                'uuid'               => Str::uuid(),
                'service_type'       => 'exchange',
                'profit_type'        => 'conversion_spread',
                'currency'           => $feeCurrency,
                'amount'             => $spreadProfitStr,
                'merchant_id'        => $merchantId,
                'reference_type'     => 'conversion',
                'reference_id'       => $conversion->id,
                'physical_location'  => $physicalLocation,
                'treasury_wallet_id' => $treasuryWalletId,
                'chain'              => $chain,
            ]);
        }
    }

    /**
     * Find treasury with sufficient USDT for INR→USDT payout.
     */
    private function getTreasuryForPayout(string $required): array
    {
        $preferredChains = ['TRC20', 'BEP20', 'ERC20'];

        foreach ($preferredChains as $chain) {
            $treasury = TreasuryWallet::where('chain', $chain)
                ->where('is_active', true)
                ->whereRaw('cached_usdt_balance >= ?', [$required])
                ->lockForUpdate()
                ->first();

            if ($treasury) {
                return [$treasury, $chain];
            }
        }

        throw new \RuntimeException(
            // 'Conversion temporarily unavailable (USDT liquidity issue). Please try later.'
            'Conversion temporarily unavailable. Please try again later or contact support.'
        );
    }

    /**
     * Webhook + notification for completed conversion.
     */
    public function sendConversionWebhook(Conversion $conversion, Merchant $merchant): void
    {
        $fromDecimals = $this->getDecimals($conversion->from_currency);
        $toDecimals   = $this->getDecimals($conversion->to_currency);
        $feeDecimals  = $this->getDecimals($conversion->fee_currency);

        $this->webhook->dispatch($merchant->id, 'conversion.completed', [
            'conversion_id'  => $conversion->uuid,
            'from_currency'  => $conversion->from_currency,
            'to_currency'    => $conversion->to_currency,
            'from_amount'    => MoneyService::formatToDecimals($conversion->from_amount, $fromDecimals),
            'to_amount'      => MoneyService::formatToDecimals($conversion->to_amount, $toDecimals),
            'effective_rate' => MoneyService::formatToDecimals($conversion->effective_rate, 6),
            'fee_amount'     => MoneyService::formatToDecimals($conversion->fee_amount, $feeDecimals),
            'fee_currency'   => $conversion->fee_currency,
            'payout_mode'    => $conversion->payout_mode,
            'payout_status'  => $conversion->payout_status,
            'payout_reference' => $conversion->payout_reference,
            'payout_settled_at' => $conversion->payout_settled_at,
            'completed_at'   => $conversion->completed_at,
        ]);

        $this->notification->send(
            $merchant->id,
            'conversion_completed',
            "Conversion completed: " .
            MoneyService::formatToDecimals($conversion->from_amount, $fromDecimals) .
            " {$conversion->from_currency} → " .
            MoneyService::formatToDecimals($conversion->to_amount, $toDecimals) .
            " {$conversion->to_currency}"
        );
    }

    // ─── Utility Helpers ──────────────────────────────────────

    private function getFromCurrency(string $direction): string
    {
        return match ($direction) {
            'usdt_to_inr' => 'USDT',
            'inr_to_usdt' => 'INR',
            default       => throw new \InvalidArgumentException("Unknown direction: {$direction}"),
        };
    }

    private function getDecimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> 6,
            'INR'        => 2,
            default      => 6,
        };
    }

    private function getDefaultMinAmount(string $direction): string
    {
        return match ($direction) {
            'usdt_to_inr' => SystemSetting::get('exchange_min_usdt', '10'),
            'inr_to_usdt' => SystemSetting::get('exchange_min_inr', '500'),
            default       => '0',
        };
    }
}