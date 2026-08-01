<?php
// app/Services/SweepService.php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\GasWallet;
use App\Models\HdDepositAddress;
use App\Models\MainWallet;
use App\Models\PaymentOrder;
use App\Models\TreasurySweepBatch;
use App\Jobs\SweepHdToMain;
use App\Support\LogSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SweepService
{
    public function __construct(
        private TatumService           $tatum,
        private WalletService          $walletService,
        private WebhookService         $webhook,
        private SweepResolutionService $sweepResolutionService,
        private FeeSweepService        $feeSweepService
    ) {}

    // ═══════════════════════════════════════════════════════════
    // MAIN SWEEP ORCHESTRATOR
    // ═══════════════════════════════════════════════════════════

    /**
     * Feature 3: Updated to route to correct sweep method.
     * USDT: send gas first → wait → sweep USDT
     * Native coins: no gas needed → sweep native directly (keep small reserve)
     */
    public function sweepHdToMain(int $paymentOrderId): void
    {
        $order     = PaymentOrder::findOrFail($paymentOrderId);
        $hdAddress = HdDepositAddress::where('payment_order_id', $paymentOrderId)
            ->with('masterKey')
            ->firstOrFail();
        $mainWallet = MainWallet::findOrFail($hdAddress->main_wallet_id);

        Log::info('Sweep starting for order', LogSanitizer::sanitize([
            'order_id' => $paymentOrderId,
            'chain'    => $order->chain,
            'currency' => $order->currency,
            'address'  => $hdAddress->address,
        ]));

        // Feature 3: Route to correct sweep flow
        if ($order->isNativeCoin()) {
            $this->sweepNativeCoinFlow($order, $hdAddress, $mainWallet);
        } else {
            $this->sweepUsdtFlow($order, $hdAddress, $mainWallet);
        }
    }

    // ─── USDT Sweep Flow ──────────────────────────────────────

    private function sweepUsdtFlow(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        MainWallet       $mainWallet
    ): void {
        $gasWallet = GasWallet::getForChain($order->chain);

        // BCMath comparison for sweep threshold
        $balance        = $this->tatum->getUsdtBalance($order->chain, $hdAddress->address);
        $sweepThreshold = (string) \App\Models\SystemSetting::get('sweep_threshold_usdt', 5);

        if (bccomp($balance, $sweepThreshold, 6) < 0) {
            Log::info('Sweep: USDT balance too low', LogSanitizer::sanitize([
                'balance'   => $balance,
                'threshold' => $sweepThreshold,
            ]));
            return;
        }

        try {
            $gasTxRef = $this->sendGasToHdAddress($order, $hdAddress, $gasWallet);

            \App\Jobs\PollKmsAndResolve::dispatch(
                $gasTxRef,
                $order->chain,
                $order->id,
                $hdAddress->id,
                $mainWallet->id
            )->onQueue('sweeps');

        } catch (\Exception $e) {
            $this->handleSweepError($order, $e);
            throw $e;
        }
    }

    // ─── Feature 3: Native Coin Sweep Flow ───────────────────

    /**
     * Native coin sweep flow.
     *
     * Key difference from USDT:
     * - NO gas wallet needed (native token pays its own gas)
     * - Keep small reserve on HD address for the tx fee itself
     * - Send (balance - reserve) to main wallet
     * - No PollKmsAndResolve chain needed for gas — go directly to sweep
     *
     * Example for TRX:
     *   HD address has 100 TRX
     *   Reserve: 2 TRX (for bandwidth/energy)
     *   Sweep: 98 TRX to main wallet
     */
    private function sweepNativeCoinFlow(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        MainWallet       $mainWallet
    ): void {
        $currency = strtoupper($order->currency);
        $decimals = $this->tatum->getNativeDecimals($order->chain);

        // Get current balance
        $balance = $this->tatum->getNativeBalance($order->chain, $hdAddress->address);

        // Check sweep threshold
        if ($this->walletService->isBelowSweepThreshold($order->chain, $currency, $balance)) {
            Log::info('Sweep: native coin balance too low', LogSanitizer::sanitize([
                'currency' => $currency,
                'balance'  => $balance,
            ]));
            return;
        }

        // Calculate sweep amount (balance - gas reserve)
        $reserve     = $this->walletService->getNativeCoinSweepReserve($order->chain);
        $sweepAmount = MoneyService::sub($balance, $reserve, $decimals);

        if (MoneyService::compare($sweepAmount, '0', $decimals) <= 0) {
            Log::info('Sweep: native coin balance insufficient after reserve', LogSanitizer::sanitize([
                'balance' => $balance,
                'reserve' => $reserve,
            ]));
            return;
        }

        try {
            $txRef = $this->sweepNativeCoin(
                $order, $hdAddress, $mainWallet, $sweepAmount
            );

            // Dispatch KMS poll → confirm → finalize (same flow as USDT sweep)
            \App\Jobs\PollKmsAndResolve::dispatch(
                $txRef,
                $order->chain,
                $order->id,
                $hdAddress->id,
                $mainWallet->id,
                0,     // attemptsDone
                30,    // maxAttempts
                10,    // intervalSeconds
                'native_coin' // sweepType marker
            )->onQueue('sweeps');

        } catch (\Exception $e) {
            $this->handleSweepError($order, $e);
            throw $e;
        }
    }

    // ─── Send Gas to HD Address (USDT only) ───────────────────

    private function sendGasToHdAddress(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        GasWallet        $gasWallet
    ): string {
        $gasAmount      = $this->walletService->getSweepGasNative($order->chain);
        $nativeDecimals = $order->chain === 'TRC20' ? 6 : 18;
        $gasAmountStr   = MoneyService::formatToDecimals($gasAmount, $nativeDecimals);

        $fee = [];
        if (in_array($order->chain, ['BEP20', 'ERC20'])) {
            $fee = $this->tatum->estimateEvmNativeFee(
                $order->chain, $gasWallet->address, $hdAddress->address
            );
        }

        $txRef = $this->tatum->sendNative(
            chain:       $order->chain,
            toAddress:   $hdAddress->address,
            amount:      $gasAmountStr,
            signatureId: $gasWallet->tatum_signature_id,
            fee:         $fee
        );

        $btx = BlockchainTransaction::create([
            'uuid'                   => Str::uuid(),
            'payment_order_id'       => $order->id,
            'merchant_id'            => $order->merchant_id,
            'tx_type'                => 'gas_to_hd_address',
            'chain'                  => $order->chain,
            'token'                  => $this->tatum->getNativeToken($order->chain),
            'from_address'           => $gasWallet->address,
            'to_address'             => $hdAddress->address,
            'amount'                 => $gasAmountStr,
            'kms_tx_ref'             => $txRef,
            'tx_hash'                => null,
            'required_confirmations' => $order->required_confirmations,
            'status'                 => 'broadcasting',
        ]);

        $order->update([
            'sweep_gas_tx_hash' => $txRef,
            'sweep_status'      => 'gas_sent',
        ]);

        // Raw DB for 18-decimal precision
        DB::statement(
            'UPDATE gas_wallets
             SET cached_native_balance = cached_native_balance - ?
             WHERE id = ?',
            [$gasAmountStr, $gasWallet->id]
        );

        Log::info('Gas sent to HD address', LogSanitizer::sanitize([
            'tx_ref' => $txRef,
            'amount' => $gasAmountStr,
            'chain'  => $order->chain,
            'btx_id' => $btx->id,
        ]));

        return $txRef;
    }

    // ═══════════════════════════════════════════════════════════
    // SWEEP USDT (HD → Main)
    // ═══════════════════════════════════════════════════════════

    public function sweepUsdt(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        MainWallet       $mainWallet,
        string           $balance
    ): string {
        // FIX: Define balanceStr before chain-specific block (TRC20 fix)
        $usdtDecimals = $this->tatum->getUsdtDecimals($order->chain);
        $balanceStr   = MoneyService::formatToDecimals($balance, $usdtDecimals);

        $fee = [];
        if (in_array($order->chain, ['BEP20', 'ERC20'])) {
            $fee = $this->tatum->estimateEvmTokenFee(
                $order->chain,
                $hdAddress->address,
                $mainWallet->address,
                $balanceStr
            );
        }

        $nonce = $this->getNonce($order->chain, $hdAddress->address);

        $txRef = $this->tatum->sendUsdt(
            chain:       $order->chain,
            toAddress:   $mainWallet->address,
            amount:      $balanceStr,
            signatureId: $hdAddress->masterKey->tatum_signature_id,
            nonce:       $nonce,
            hdIndex:     $hdAddress->hd_index,
            fee:         $fee,
            feeLimit:    100
        );

        BlockchainTransaction::create([
            'uuid'                   => Str::uuid(),
            'payment_order_id'       => $order->id,
            'merchant_id'            => $order->merchant_id,
            'tx_type'                => 'sweep_hd_to_main',
            'chain'                  => $order->chain,
            'token'                  => 'USDT',
            'from_address'           => $hdAddress->address,
            'to_address'             => $mainWallet->address,
            'amount'                 => $balanceStr,
            'kms_tx_ref'             => $txRef,
            'tx_hash'                => null,
            'required_confirmations' => $order->required_confirmations,
            'status'                 => 'broadcasting',
        ]);

        $order->update([
            'sweep_tx_hash' => $txRef,
            'sweep_status'  => 'in_progress',
        ]);

        Log::info('USDT sweep initiated', LogSanitizer::sanitize([
            'tx_ref'   => $txRef,
            'amount'   => $balanceStr,
            'chain'    => $order->chain,
            'hd_index' => $hdAddress->hd_index,
        ]));

        return $txRef;
    }

    // ═══════════════════════════════════════════════════════════
    // Feature 3: SWEEP NATIVE COIN (HD → Main)
    // ═══════════════════════════════════════════════════════════

    /**
     * Send native coin from HD address to main wallet.
     *
     * Uses sendNative() — same as gas topup but from HD address.
     * HD address is mnemonic type → hdIndex IS required.
     *
     * The native token pays for its own gas:
     *   amount = balance - reserve
     *   The reserve stays on HD address to cover the transaction fee
     */
    public function sweepNativeCoin(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        MainWallet       $mainWallet,
        string           $sweepAmount
    ): string {
        $currency = strtoupper($order->currency);
        $decimals = $this->tatum->getNativeDecimals($order->chain);
        $amountStr= MoneyService::formatToDecimals($sweepAmount, $decimals);

        // Estimate fee for EVM chains
        $fee = [];
        if (in_array($order->chain, ['BEP20', 'ERC20'])) {
            try {
                $fee = $this->tatum->estimateEvmNativeFee(
                    $order->chain,
                    $hdAddress->address,
                    $mainWallet->address
                );
            } catch (\Exception $e) {
                Log::warning('sweepNativeCoin: fee estimation failed, using defaults', [
                    'chain' => $order->chain,
                    'error' => $e->getMessage(),
                ]);
                $fee = ['gas_limit' => 21000, 'gas_price' => $order->chain === 'BEP20' ? '5' : '20'];
            }
        }

        // Get nonce for EVM
        $nonce = $this->getNonce($order->chain, $hdAddress->address);

        // For EVM: send via token transaction with hdIndex
        // For TRC20: send TRX with hdIndex
        // Note: sendNative doesn't support hdIndex in standard Tatum v3
        // For HD mnemonic wallets, we use a different endpoint

        if ($order->chain === 'TRC20') {
            // TRX from HD mnemonic — uses public TatumService method
            $txRef = $this->tatum->sendTrxFromHd(
                $mainWallet->address,
                $amountStr,
                $hdAddress->masterKey->tatum_signature_id,
                $hdAddress->hd_index
            );
        } else {
            // BNB/ETH from HD mnemonic — uses public TatumService method
            $txRef = $this->tatum->sendEvmNativeFromHd(
                $order->chain,
                $mainWallet->address,
                $amountStr,
                $hdAddress->masterKey->tatum_signature_id,
                $hdAddress->hd_index,
                $nonce,
                $fee
            );
        }

        BlockchainTransaction::create([
            'uuid'                   => Str::uuid(),
            'payment_order_id'       => $order->id,
            'merchant_id'            => $order->merchant_id,
            'tx_type'                => 'native_coin_sweep',
            'chain'                  => $order->chain,
            'token'                  => $currency,
            'from_address'           => $hdAddress->address,
            'to_address'             => $mainWallet->address,
            'amount'                 => $amountStr,
            'kms_tx_ref'             => $txRef,
            'tx_hash'                => null,
            'required_confirmations' => $order->required_confirmations,
            'status'                 => 'broadcasting',
        ]);

        $order->update([
            'sweep_tx_hash' => $txRef,
            'sweep_status'  => 'in_progress',
        ]);

        Log::info('Native coin sweep initiated', LogSanitizer::sanitize([
            'tx_ref'   => $txRef,
            'currency' => $currency,
            'amount'   => $amountStr,
            'chain'    => $order->chain,
            'hd_index' => $hdAddress->hd_index,
        ]));

        return $txRef;
    }

    

    

    // ═══════════════════════════════════════════════════════════
    // FINALIZE SWEEP
    // ═══════════════════════════════════════════════════════════

    /**
     * Feature 3: Updated to handle native coin balance updates.
     * Native coins update cached_bnb/trx/eth_balance on main wallet.
     */
    public function finalizeSweep(
        PaymentOrder     $order,
        HdDepositAddress $hdAddress,
        MainWallet       $mainWallet,
        string           $sweepTxId,
        string           $balance
    ): void {
        $isNative = $order->isNativeCoin();
        $currency = strtoupper($order->currency);
        $decimals = $order->getTokenDecimals();

        DB::transaction(function () use (
            $order, $hdAddress, $mainWallet,
            $sweepTxId, $balance, $isNative, $currency, $decimals
        ) {
            $order->update([
                'sweep_status'  => 'completed',
                'swept_at'      => now(),
                'status'        => 'completed',
                'sweep_tx_hash' => $sweepTxId,
            ]);

            $hdAddress->deactivate();
            $mainWallet->decrement('pending_sweep_in_count');

            if ($isNative) {
                // Feature 3: Update native coin cached balance on main wallet
                $cachedField = 'cached_' . strtolower($currency) . '_balance';
                DB::statement(
                    "UPDATE main_wallets
                     SET {$cachedField} = {$cachedField} + ?,
                         last_used_at = ?
                     WHERE id = ?",
                    [
                        MoneyService::formatToDecimals($balance, $decimals),
                        now(),
                        $mainWallet->id,
                    ]
                );
            } else {
                // USDT: update cached_usdt_balance
                DB::statement(
                    'UPDATE main_wallets
                     SET cached_usdt_balance = cached_usdt_balance + ?,
                         last_used_at = ?
                     WHERE id = ?',
                    [
                        MoneyService::formatToDecimals($balance, $decimals),
                        now(),
                        $mainWallet->id,
                    ]
                );
            }
        });

        // Cancel Tatum subscription
        if ($hdAddress->tatum_subscription_id) {
            try {
                $this->tatum->cancelSubscription($hdAddress->tatum_subscription_id);
            } catch (\Exception $e) {
                Log::warning('Subscription cancel failed', LogSanitizer::sanitize([
                    'error' => $e->getMessage(),
                ]));
            }
        }

        Log::info('Sweep finalized', LogSanitizer::sanitize([
            'order_id' => $order->id,
            'currency' => $currency,
            'sweep_tx' => $sweepTxId,
            'amount'   => $balance,
        ]));
    }

    // ═══════════════════════════════════════════════════════════
    // FEE SWEEP
    // ═══════════════════════════════════════════════════════════

    public function sweepFeesToTreasury(int $mainWalletId): void
    {
        $this->feeSweepService->sweepFeesToTreasury($mainWalletId);
    }

    public function finalizeFeeSweepBatch(
        TreasurySweepBatch $batch,
        string             $txRef,
        int                $mainWalletId,
        int                $treasuryWalletId,
        string             $chain,
        string             $totalAmountStr,
        array              $feeIds
    ): void {
        $this->feeSweepService->finalizeFeeSweepBatch(
            $batch, $txRef, $mainWalletId,
            $treasuryWalletId, $chain, $totalAmountStr, $feeIds
        );
    }

    // ═══════════════════════════════════════════════════════════
    // ERROR HANDLING
    // ═══════════════════════════════════════════════════════════

    private function handleSweepError(PaymentOrder $order, \Exception $e): void
    {
        Log::error('Sweep failed for order', LogSanitizer::sanitize([
            'order_id' => $order->id,
            'currency' => $order->currency,
            'error'    => $e->getMessage(),
        ]));

        // Atomic conditional increment
        $updated = PaymentOrder::where('id', $order->id)
            ->where('sweep_retry_count', '<', 3)
            ->update(['sweep_retry_count' => DB::raw('sweep_retry_count + 1')]);

        if ($updated) {
            $order->refresh();

            if ($order->sweep_retry_count < 3) {
                SweepHdToMain::dispatch($order->id)
                    ->delay(now()->addMinutes(15))
                    ->onQueue('sweeps');
            } else {
                $order->update(['sweep_status' => 'failed']);
                Log::critical('Sweep max retries reached', LogSanitizer::sanitize([
                    'order_id' => $order->id,
                    'currency' => $order->currency,
                ]));
            }
        }
    }

    // ═══════════════════════════════════════════════════════════
    // PRIVATE HELPERS
    // ═══════════════════════════════════════════════════════════

    private function getNonce(string $chain, string $address): ?int
    {
        if (!in_array($chain, ['BEP20', 'ERC20'])) {
            return null;
        }
        return \App\Models\NonceTracker::getNextNonce($address, $chain);
    }
}