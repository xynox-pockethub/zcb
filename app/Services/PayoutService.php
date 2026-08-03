<?php
// app/Services/PayoutService.php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\MainWallet;
use App\Models\Merchant;
use App\Models\MerchantSettlementWallet;
use App\Models\NonceTracker;
use App\Models\Payout;
use App\Models\SettlementWalletLedger;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PayoutService
{
    public function __construct(
        private TatumService        $tatum,
        private WalletService       $walletService,
        private WebhookService      $webhook,
        private NotificationService $notification,
        private IndpayService       $indpay
    ) {}

    // ─── Create Payout Request ────────────────────────────────

    public function createPayout(
        Merchant $merchant,
        array    $data,
        bool     $twoFaVerified = false
    ): Payout {
        $currency      = strtoupper((string) ($data['currency'] ?? ''));
        $amountStr     = MoneyService::formatToDecimals(
            (string) $data['amount'],
            MerchantSettlementWallet::getDecimals($currency)
        );
        $settings      = $merchant->payoutSettings;

        // Validate limits
        [$valid, $error] = $settings->isWithinLimits($currency, $amountStr);
        if (!$valid) {
            throw new \InvalidArgumentException($error);
        }

        // Check daily limit
        $this->checkDailyLimit($merchant, $currency, $amountStr);

        // $requiresApproval = $settings->requiresApproval($currency, $amountStr);
        // No manual approval — all payouts auto-approved
        $requiresApproval = false;

        // FIX: All logic inside single transaction
        //      Previous code had unreachable auto-process block after return
        $payout = DB::transaction(function () use (
            $merchant, $data, $currency, $amountStr,
            $requiresApproval, $twoFaVerified
        ) {
            $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$wallet->hasAvailableBalance($currency, $amountStr)) {
                throw new \InvalidArgumentException(
                    "Insufficient {$currency} balance. " .
                    "Available: " . $wallet->getAvailable($currency)
                );
            }

            // Calculate gas fee for USDT; native payouts have no gas fee deducted.
            $gasFee    = MoneyService::formatToDecimals('0', MerchantSettlementWallet::getDecimals($currency));
            $netAmount = $amountStr;

            if ($currency === 'USDT' && !empty($data['chain'])) {
                $gasFee    = MoneyService::formatToDecimals(
                    (string) $this->walletService->calculateGasFee($data['chain']),
                    6
                );
                $netAmount = MoneyService::sub($amountStr, $gasFee, 6);

                if (bccomp($netAmount, '0', 6) <= 0) {
                    throw new \InvalidArgumentException(
                        'Amount too small after gas fee deduction'
                    );
                }
            }

            $payout = Payout::create([
                'uuid'                  => Str::uuid(),
                'merchant_id'           => $merchant->id,
                'initiated_by'          => 'merchant',
                'currency'              => $currency,
                'gross_amount'          => $amountStr,
                'gas_fee'               => $gasFee,
                'net_amount'            => $netAmount,
                'chain'                 => $data['chain'] ?? null,
                'to_wallet_address'     => $data['wallet_address'] ?? null,
                'withdrawal_address_id' => $data['withdrawal_address_id'] ?? null,
                'from_main_wallet_id'   => $data['main_wallet_id'] ?? null,
                'bank_account_id'       => $data['bank_account_id'] ?? null,
                'status'                => $requiresApproval ? 'pending' : 'approved',
                'requires_approval'     => $requiresApproval,
                'approved_at'           => $requiresApproval ? null : now(),
                'two_fa_verified'       => $twoFaVerified,
                'two_fa_verified_at'    => $twoFaVerified ? now() : null,
            ]);

            $this->lockBalance($wallet, $currency, $amountStr, $payout->id);

            return $payout;
        });

        // FIX: Process AFTER transaction commits (was unreachable before)
        if (!$requiresApproval) {
            $this->processPayout($payout->fresh());
        }

        return $payout;
    }

    // ─── Process Payout ───────────────────────────────────────

    public function processPayout(Payout $payout): void
    {
        if ($payout->currency === 'USDT') {
            $this->processUsdtPayout($payout);
            return;
        }
        if (TatumService::isNativeCoin($payout->currency)) {
            $this->processNativePayout($payout);
            return;
        }
        if ($payout->currency === 'INR') {
            $this->processIndpayPayout($payout);
        }
    }

    // ─── Process USDT Payout ──────────────────────────────────

    private function processUsdtPayout(Payout $payout): void
    {
        try {
            $mainWallet = MainWallet::findOrFail($payout->from_main_wallet_id);
            $this->validatePayoutDispatch($payout, $mainWallet, $payout->net_amount, 'USDT');

            $nonce = null;
            if (in_array($payout->chain, ['BEP20', 'ERC20'])) {
                $nonce = NonceTracker::getNextNonce(
                    $mainWallet->address,
                    $payout->chain
                );
            }

            $fee = [];
            if (in_array($payout->chain, ['BEP20', 'ERC20'])) {
                $fee = $this->tatum->estimateEvmTokenFee(
                    $payout->chain,
                    $mainWallet->address,
                    $payout->to_wallet_address,
                    MoneyService::formatToDecimals($payout->net_amount, 6)
                );
            }

            $txRef = $this->tatum->sendUsdt(
                chain:       $payout->chain,
                toAddress:   $payout->to_wallet_address,
                amount:      MoneyService::formatToDecimals($payout->net_amount, 6),
                signatureId: $mainWallet->tatum_signature_id,
                nonce:       $nonce,
                hdIndex:     null,
                fee:         $fee,
                feeLimit:    100
            );

            DB::transaction(function () use ($payout, $mainWallet, $txRef) {
                BlockchainTransaction::create([
                    'uuid'                   => Str::uuid(),
                    'payout_id'              => $payout->id,
                    'merchant_id'            => $payout->merchant_id,
                    'tx_type'                => 'payout_to_merchant',
                    'chain'                  => $payout->chain,
                    'token'                  => 'USDT',
                    'from_address'           => $mainWallet->address,
                    'to_address'             => $payout->to_wallet_address,
                    'amount'                 => MoneyService::formatToDecimals($payout->net_amount, 6),
                    'kms_tx_ref'             => $txRef,
                    'tx_hash'                => null,
                    'required_confirmations' => $this->walletService
                        ->getRequiredConfirmations($payout->chain),
                    'status' => 'broadcasting',
                ]);

                $payout->update(['status' => 'in_transit']);
                $mainWallet->increment('pending_payout_count');
            });

            Log::info('USDT payout sent to KMS queue', [
                'payout_id' => $payout->uuid,
                'tx_ref'    => $txRef,
                'amount'    => $payout->net_amount,
            ]);

        } catch (\Exception $e) {
            Log::error('USDT payout failed: ' . $e->getMessage(), [
                'payout_id' => $payout->id,
            ]);

            // FIX: Atomic retry increment
            $updated = Payout::where('id', $payout->id)
                ->whereRaw('retry_count < max_retries')
                ->update([
                    'status'         => 'failed',
                    'failure_reason' => $e->getMessage(),
                    'retry_count'    => DB::raw('retry_count + 1'),
                    'next_retry_at'  => now()->addMinutes(
                        SystemSetting::get('payout_retry_delay_minutes', 30)
                    ),
                ]);

            if (!$updated) {
                // Max retries reached — reverse
                $this->reversePayout($payout->fresh(), $e->getMessage());
            }
        }
    }

    private function processNativePayout(Payout $payout): void
    {
        try {
            $mainWallet = MainWallet::findOrFail($payout->from_main_wallet_id);
            $this->validatePayoutDispatch($payout, $mainWallet, $payout->net_amount, $payout->currency);

            $nonce = null;
            if (in_array($payout->chain, ['BEP20', 'ERC20'], true)) {
                $nonce = NonceTracker::getNextNonce(
                    $mainWallet->address,
                    $payout->chain
                );
            }

            $fee = [];
            if (in_array($payout->chain, ['BEP20', 'ERC20'], true)) {
                $fee = $this->tatum->estimateEvmNativeFee(
                    $payout->chain,
                    $mainWallet->address,
                    $payout->to_wallet_address
                );
            }

            $amount = MoneyService::formatToDecimals(
                $payout->net_amount,
                MerchantSettlementWallet::getDecimals($payout->currency)
            );

            $txRef = $this->tatum->sendNative(
                chain:       $payout->chain,
                toAddress:   $payout->to_wallet_address,
                amount:      $amount,
                signatureId: $mainWallet->tatum_signature_id,
                fee:         $fee,
                nonce:       $nonce
            );

            DB::transaction(function () use ($payout, $mainWallet, $txRef, $amount) {
                BlockchainTransaction::create([
                    'uuid'                   => Str::uuid(),
                    'payout_id'              => $payout->id,
                    'merchant_id'            => $payout->merchant_id,
                    'tx_type'                => 'payout_to_merchant',
                    'chain'                  => $payout->chain,
                    'token'                  => $payout->currency,
                    'from_address'           => $mainWallet->address,
                    'to_address'             => $payout->to_wallet_address,
                    'amount'                 => $amount,
                    'kms_tx_ref'             => $txRef,
                    'tx_hash'                => null,
                    'required_confirmations' => $this->walletService
                        ->getRequiredConfirmations($payout->chain, $payout->currency),
                    'status' => 'broadcasting',
                ]);

                $payout->update(['status' => 'in_transit']);
                $mainWallet->increment('pending_payout_count');
            });

            Log::info('Native payout sent to KMS queue', [
                'payout_id' => $payout->uuid,
                'currency'  => $payout->currency,
                'tx_ref'    => $txRef,
                'amount'    => $amount,
            ]);
        } catch (\Exception $e) {
            Log::error('Native payout failed: ' . $e->getMessage(), [
                'payout_id' => $payout->id,
            ]);

            $updated = Payout::where('id', $payout->id)
                ->whereRaw('retry_count < max_retries')
                ->update([
                    'status'         => 'failed',
                    'failure_reason' => $e->getMessage(),
                    'retry_count'    => DB::raw('retry_count + 1'),
                    'next_retry_at'  => now()->addMinutes(
                        SystemSetting::get('payout_retry_delay_minutes', 30)
                    ),
                ]);

            if (!$updated) {
                $this->reversePayout($payout->fresh(), $e->getMessage());
            }
        }
    }

    private function validatePayoutDispatch(Payout $payout, MainWallet $mainWallet, string $amount, string $currency): void
    {
        if (blank($payout->to_wallet_address)) {
            throw new \RuntimeException('Payout destination address is required before blockchain dispatch.');
        }

        if (bccomp($amount, '0', 6) <= 0) {
            throw new \RuntimeException('Payout amount must be greater than zero.');
        }

        if ($payout->requires_approval && (blank($payout->approved_by) || blank($payout->approved_at))) {
            throw new \RuntimeException('Payout requires approval before blockchain dispatch.');
        }

        if ($mainWallet->chain !== $payout->chain) {
            throw new \RuntimeException('Payout chain does not match the assigned main wallet.');
        }

        if ($mainWallet->status !== 'active') {
            throw new \RuntimeException('Assigned main wallet is not active.');
        }

        if (blank($mainWallet->tatum_signature_id)) {
            throw new \RuntimeException('Assigned main wallet is missing a Tatum signature ID.');
        }

        $expectedCurrency = match ($currency) {
            'USDT' => 'USDT',
            'BNB' => 'BNB',
            'TRX' => 'TRX',
            'ETH' => 'ETH',
            default => $currency,
        };

        if ($expectedCurrency !== $payout->currency) {
            throw new \RuntimeException('Payout currency and dispatch currency do not match.');
        }

        if (BlockchainTransaction::where('payout_id', $payout->id)
            ->whereIn('status', ['broadcasting', 'confirming', 'confirmed'])
            ->exists()) {
            throw new \RuntimeException('Payout has already been dispatched to the blockchain.');
        }
    }

    /** Initiate a locked INR withdrawal through Indpay. It is never completed
     * until a separate verified payout-status response is received. */
    private function processIndpayPayout(Payout $payout): void
    {
        try {
            $account = $payout->bankAccount;
            if (!$account || !$account->is_verified || !$account->is_active) {
                throw new \RuntimeException('Verified active bank account is required');
            }
            $providerOrderId = 'PO' . now()->format('ymdHis') . strtoupper(Str::random(10));
            $response = $this->indpay->createPayout([
                'account_no' => decrypt($account->account_number_encrypted),
                'ifsc_code' => $account->ifsc_code,
                'mobile_no' => $payout->merchant->phone ?: '0000000000',
                'email_id' => $payout->merchant->email,
                'branch' => $account->branch_name ?: '',
                'bene_name' => $account->account_holder_name,
                'bank_name' => $account->bank_name ?: '',
                'transferType' => 'IMPS',
                'remark' => 'Platform INR withdrawal ' . $payout->uuid,
                'order_id' => $providerOrderId,
                'amount' => MoneyService::formatToDecimals($payout->net_amount, 2),
            ]);
            $status = strtoupper((string) ($response['status'] ?? ''));
            if (!in_array($status, ['PENDING', 'PROCESSING', 'SUCCESS'], true)) {
                throw new \RuntimeException('Indpay rejected payout request');
            }
            $payout->update([
                'inr_provider' => 'indpay', 'indpay_order_id' => $providerOrderId,
                'indpay_txn_id' => $response['txn_id'] ?? null,
                'indpay_raw_response' => $response,
                'status' => $status === 'SUCCESS' ? 'processing' : 'in_transit',
            ]);
        } catch (\Throwable $e) {
            $this->reversePayout($payout->fresh(), 'INR provider initiation failed');
            Log::error('Indpay payout initiation failed', ['payout_id' => $payout->id, 'error' => $e->getMessage()]);
        }
    }

    /** Poll Indpay before marking an INR payout completed. */
    public function verifyIndpayPayout(Payout $payout): Payout
    {
        if ($payout->currency !== 'INR' || $payout->inr_provider !== 'indpay' || blank($payout->indpay_order_id)) {
            throw new \InvalidArgumentException('Not an Indpay INR payout');
        }
        if (in_array($payout->status, ['completed', 'reversed', 'rejected'])) return $payout;
        $response = $this->indpay->payoutStatus($payout->indpay_order_id);
        $status = strtoupper((string) ($response['status'] ?? ''));
        if ($status === 'SUCCESS') {
            $amount = MoneyService::formatToDecimals((string) ($response['amount'] ?? '0'), 2);
            $expected = MoneyService::formatToDecimals($payout->net_amount, 2);
            $utr = (string) ($response['utr'] ?? '');
            if (MoneyService::compare($amount, $expected, 2) !== 0 || blank($utr)) {
                throw new \RuntimeException('Indpay payout success response has invalid amount or missing UTR');
            }
            $payout->update(['indpay_utr' => $utr, 'indpay_raw_response' => $response, 'provider_verified_at' => now()]);
            $this->completePayout($payout->fresh(), $utr);
        } elseif ($status === 'FAILED') {
            $this->reversePayout($payout, 'Indpay marked payout failed');
        }
        return $payout->fresh();
    }

    // ─── Complete Payout ──────────────────────────────────────

    public function completePayout(Payout $payout, string $txHash): void
    {
        DB::transaction(function () use ($payout, $txHash) {

            $wallet = MerchantSettlementWallet::where('merchant_id', $payout->merchant_id)
                ->lockForUpdate()
                ->firstOrFail();
            $currency = strtoupper($payout->currency);
            if (!in_array($currency, ['USDT', 'INR', 'BNB', 'TRX', 'ETH'], true)) {
                throw new \InvalidArgumentException("Invalid currency: {$currency}");
            }
            $currencyLower = strtolower($currency);
            $lockedField    = "{$currencyLower}_locked";
            $withdrawnField = "{$currencyLower}_total_withdrawn";
            $decimals       = MerchantSettlementWallet::getDecimals($currency);

            $lockedBefore = MoneyService::formatToDecimals($wallet->$lockedField, $decimals);
            $balanceAfter = MoneyService::sub($lockedBefore, $payout->gross_amount, $decimals);

            // FIX: Raw DB for precision
            DB::statement(
                "UPDATE merchant_settlement_wallets
                 SET {$lockedField} = {$lockedField} - ?,
                    {$withdrawnField} = {$withdrawnField} + ?
                 WHERE merchant_id = ?",
                [$payout->gross_amount, $payout->gross_amount, $payout->merchant_id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $payout->merchant_id,
                'currency'       => $currency,
                'entry_type'     => 'debit_payout_complete',
                'amount'         => MoneyService::formatToDecimals($payout->gross_amount, $decimals),
                'balance_before' => $lockedBefore,
                'balance_after'  => $balanceAfter,
                'reference_type' => 'payout',
                'reference_id'   => $payout->id,
                'reference_uuid' => $payout->uuid,
                'description'    => "Payout completed — {$currency} sent on chain",
                'created_by'     => 'system',
            ]);

            $payout->update([
                'status'       => 'completed',
                'completed_at' => now(),
            ]);

            BlockchainTransaction::where('payout_id', $payout->id)
                ->whereIn('status', ['broadcasting', 'confirming'])
                ->update([
                    'tx_hash'      => $txHash,
                    'status'       => 'confirmed',
                    'confirmed_at' => now(),
                ]);

            if ($payout->from_main_wallet_id) {
                $mainWallet = MainWallet::find($payout->from_main_wallet_id);
                if ($mainWallet) {
                    $mainWallet->decrement('pending_payout_count');
                    $balanceColumn = TatumService::isNativeCoin($payout->currency)
                        ? 'cached_native_balance'
                        : 'cached_usdt_balance';
                    DB::statement(
                        "UPDATE main_wallets
                         SET {$balanceColumn} = {$balanceColumn} - ?
                         WHERE id = ?",
                        [$payout->net_amount, $mainWallet->id]
                    );
                }
            }
        });

        $this->webhook->dispatch($payout->merchant_id, 'payout.completed', [
            'payout_id'   => $payout->uuid,
            'currency'    => $payout->currency,
            'amount'      => MoneyService::formatToDecimals(
                $payout->net_amount,
                $payout->currency === 'USDT' ? 6 : 2
            ),
            'destination' => $payout->to_wallet_address,
            'tx_hash'     => $txHash,
        ]);

        $this->notification->send(
            $payout->merchant_id,
            'payout_completed',
            "Withdrawal of {$payout->gross_amount} {$payout->currency} completed"
        );
    }

    // ─── Reverse Payout ───────────────────────────────────────

    public function escalatePayoutMonitoringFailure(
        Payout $payout,
        BlockchainTransaction $blockchainTransaction,
        string $reason,
        bool $retryable = false,
        ?string $transactionStatus = null
    ): void {
        DB::transaction(function () use ($payout, $blockchainTransaction, $reason, $retryable, $transactionStatus): void {
            $statusToPersist = $transactionStatus ?? 'failed';
            if (Schema::getConnection()->getDriverName() !== 'mysql' && !in_array($statusToPersist, ['pending', 'broadcasting', 'confirming', 'confirmed', 'failed'], true)) {
                $statusToPersist = 'failed';
            }

            $blockchainTransaction->update([
                'status' => $statusToPersist,
                'error_message' => $reason,
                'retry_count' => (int) $blockchainTransaction->retry_count + 1,
            ]);

            $payout->refresh();

            if ($retryable && $payout->retry_count < $payout->max_retries) {
                $payout->update([
                    'status' => 'failed',
                    'failure_reason' => $reason,
                    'retry_count' => (int) $payout->retry_count + 1,
                    'next_retry_at' => now()->addMinutes(
                        SystemSetting::get('payout_retry_delay_minutes', 30)
                    ),
                ]);
                return;
            }

            $payout->update([
                'status' => 'manual_review',
                'failure_reason' => $reason,
                'next_retry_at' => null,
            ]);
        });
    }

    public function handleTransactionMonitoringOutcome(
        Payout $payout,
        BlockchainTransaction $blockchainTransaction,
        array $txState
    ): void {
        $state = $txState['state'] ?? 'pending';
        if (!in_array($state, ['dropped', 'reorged', 'reverted', 'ambiguous'], true)) {
            return;
        }

        $reason = $txState['reason'] ?? match ($state) {
            'dropped' => 'Transaction was dropped from the mempool',
            'reorged' => 'Transaction was reorged out of the canonical chain',
            'reverted' => 'Transaction reverted on-chain',
            default => 'Transaction outcome could not be determined reliably',
        };

        $transactionStatus = match ($state) {
            'dropped' => 'dropped',
            'reorged' => 'reorged',
            'reverted' => 'reverted',
            default => 'ambiguous',
        };

        $this->escalatePayoutMonitoringFailure(
            $payout,
            $blockchainTransaction,
            $reason,
            retryable: false,
            transactionStatus: $transactionStatus
        );
    }

    public function reversePayout(Payout $payout, string $reason): void
    {
        DB::transaction(function () use ($payout, $reason) {

            $wallet = MerchantSettlementWallet::where('merchant_id', $payout->merchant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $currency = strtoupper($payout->currency);
            $currencyLower = strtolower($currency);
            $lockedField = "{$currencyLower}_locked";
            $availField  = "{$currencyLower}_available";
            $decimals    = MerchantSettlementWallet::getDecimals($currency);

            $balanceBefore = MoneyService::formatToDecimals($wallet->$availField, $decimals);
            $balanceAfter  = MoneyService::add(
                $balanceBefore,
                (string) $payout->gross_amount,
                $decimals
            );

            // FIX: Raw DB for precision
            DB::statement(
                "UPDATE merchant_settlement_wallets
                 SET {$lockedField} = {$lockedField} - ?,
                     {$availField} = {$availField} + ?
                 WHERE merchant_id = ?",
                [$payout->gross_amount, $payout->gross_amount, $payout->merchant_id]
            );

            SettlementWalletLedger::create([
                'merchant_id'    => $payout->merchant_id,
                'currency'       => $currency,
                'entry_type'     => 'credit_payout_reversal',
                'amount'         => MoneyService::formatToDecimals($payout->gross_amount, $decimals),
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
                'reference_type' => 'payout',
                'reference_id'   => $payout->id,
                'description'    => "Payout reversal: {$reason}",
                'created_by'     => 'system',
            ]);

            $payout->update([
                'status'         => 'reversed',
                'failure_reason' => $reason,
            ]);
        });

        $this->webhook->dispatch($payout->merchant_id, 'payout.failed', [
            'payout_id'      => $payout->uuid,
            'currency'       => $payout->currency,
            'amount'         => $payout->gross_amount,
            'failure_reason' => $reason,
        ]);

        $this->notification->send(
            $payout->merchant_id,
            'payout_failed',
            "Withdrawal of {$payout->gross_amount} {$payout->currency} failed: {$reason}"
        );
    }

    // ─── Lock Balance ─────────────────────────────────────────

    private function lockBalance(
        MerchantSettlementWallet $wallet,
        string                   $currency,
        string                   $amount,
        int                      $payoutId
    ): void {
        $currencyUpper = strtoupper($currency);
        $currencyLower = strtolower($currencyUpper);
        $availField    = "{$currencyLower}_available";
        $lockedField   = "{$currencyLower}_locked";
        $decimals      = MerchantSettlementWallet::getDecimals($currencyUpper);

        $balanceBefore = MoneyService::formatToDecimals($wallet->$availField, $decimals);

        if (bccomp($balanceBefore, $amount, $decimals) < 0) {
            throw new \InvalidArgumentException(
                "Insufficient {$currency} balance: available={$balanceBefore}, requested={$amount}"
            );
        }

        // FIX: Raw DB for precision
        DB::statement(
            "UPDATE merchant_settlement_wallets
             SET {$availField} = {$availField} - ?,
                 {$lockedField} = {$lockedField} + ?
             WHERE merchant_id = ?",
            [$amount, $amount, $wallet->merchant_id]
        );

        $wallet->refresh();
        $balanceAfter = MoneyService::formatToDecimals($wallet->$availField, $decimals);

        SettlementWalletLedger::create([
            'merchant_id'    => $wallet->merchant_id,
            'currency'       => strtoupper($currency),
            'entry_type'     => 'debit_payout_lock',
            'amount'         => $amount,
            'balance_before' => $balanceBefore,
            'balance_after'  => $balanceAfter,
            'reference_type' => 'payout',
            'reference_id'   => $payoutId,
            'description'    => 'Balance locked for withdrawal',
            'created_by'     => 'system',
        ]);
    }

    // ─── Daily Limit Check ────────────────────────────────────

    /**
     * FIX: Include 'pending' status in daily limit check.
     *      Previous code excluded pending payouts allowing merchants
     *      to bypass daily limits by creating multiple pending approvals.
     */
    private function checkDailyLimit(
        Merchant $merchant,
        string   $currency,
        string   $amount
    ): void {
        $settings   = $merchant->payoutSettings;
        $limitField = 'daily_limit_' . strtolower($currency);
        $decimals   = MerchantSettlementWallet::getDecimals($currency);
        $dailyLimit = MoneyService::formatToDecimals(
            (string) $settings->$limitField,
            $decimals
        );

        $todayTotal = MoneyService::formatToDecimals(
            (string) Payout::where('merchant_id', $merchant->id)
                ->where('currency', $currency)
                ->whereIn('status', [
                    'pending',    // FIX: include pending
                    'approved',
                    'processing',
                    'in_transit',
                    'completed',
                ])
                ->whereDate('created_at', today())
                ->sum('gross_amount'),
            $decimals
        );

        $newTotal = MoneyService::add($todayTotal, $amount, $decimals);

        if (bccomp($newTotal, $dailyLimit, $decimals) > 0) {
            throw new \InvalidArgumentException(
                "Daily {$currency} withdrawal limit of {$dailyLimit} would be exceeded. " .
                "Already requested today: {$todayTotal}"
            );
        }
    }
}