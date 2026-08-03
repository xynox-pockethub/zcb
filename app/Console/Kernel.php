<?php
// app/Console/Kernel.php

namespace App\Console;

use App\Console\Commands\ValidateTatumSandbox;
use App\Services\MoneyService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    protected $commands = [
        ValidateTatumSandbox::class,
    ];
    protected function schedule(Schedule $schedule): void
    {
        // ── Every Minute ──────────────────────────────────────
        $schedule->job(
            new \App\Jobs\ProcessCreditQueue, 'credit'
        )->everyMinute()->withoutOverlapping();

        $schedule->call(fn() => $this->checkConfirmations())
            ->everyMinute()->name('check-confirmations')->withoutOverlapping();

        $schedule->call(fn() => $this->checkPayoutConfirmations())
            ->everyMinute()->name('check-payout-confirmations')->withoutOverlapping();

        $schedule->call(fn() => $this->retryFailedPayouts())
            ->everyMinute()->name('retry-failed-payouts')->withoutOverlapping();

        $schedule->call(fn() => $this->retryFailedWebhooks())
            ->everyMinute()->name('retry-failed-webhooks')->withoutOverlapping();

        // Provider callbacks are not trusted as settlement confirmation. Polling
        // gives recovery when callbacks are delayed, missing or malformed.
        $schedule->call(fn() => $this->pollIndpayTransactions())
            ->everyMinute()->name('poll-indpay-transactions')->withoutOverlapping();

        // ── Every 5 Minutes ───────────────────────────────────
        $schedule->call(fn() => $this->expirePaymentOrders())
            ->everyFiveMinutes()->name('expire-payment-orders')->withoutOverlapping();

        $schedule->call(fn() => $this->checkAndSweepHdAddresses())
            ->everyFiveMinutes()->name('check-hd-sweeps')->withoutOverlapping();

        // ── Every 30 Minutes ──────────────────────────────────
        $schedule->job(
            new \App\Jobs\UpdateGasFeeTracker, 'default'
        )->everyThirtyMinutes()->withoutOverlapping();

        $schedule->job(
            new \App\Jobs\UpdateConversionRates, 'default'
        )->everyThirtyMinutes()->withoutOverlapping();

        // ── Every Hour ────────────────────────────────────────
        $schedule->call(fn() => $this->reconcileBalances())
            ->hourly()->name('reconcile-balances')->withoutOverlapping();

        $schedule->call(fn() => $this->reconcileIndpayBalance())
            ->hourly()->name('reconcile-indpay-balance')->withoutOverlapping();

        $schedule->call(fn() => $this->monitorGasWallets())
            ->hourly()->name('monitor-gas-wallets')->withoutOverlapping();

        $schedule->call(fn() => $this->monitorTreasuryWallets())
            ->hourly()->name('monitor-treasury-wallets')->withoutOverlapping();

        // ── Weekly (Sunday 20:30 UTC = Monday 2AM IST) ────────
        $schedule->call(fn() => $this->sweepFeesToTreasury())
            ->weeklyOn(0, '20:30')->name('weekly-fee-sweep')->withoutOverlapping();
    }

    // ─── Check Payment Confirmations ─────────────────────────

    private function checkConfirmations(): void
    {
        $walletService  = app(\App\Services\WalletService::class);
        $paymentService = app(\App\Services\PaymentService::class);
        $tatumService   = app(\App\Services\TatumService::class);

        // FIX: Use chunkById
        \App\Models\PaymentOrder::whereIn('status', ['detecting', 'confirming'])
            ->whereNotNull('payment_tx_hash')
            ->whereNotNull('payment_block_number')
            ->chunkById(50, function ($orders) use (
                $walletService, $paymentService, $tatumService
            ) {
                foreach ($orders as $order) {
                    try {
                        $txBlock = $tatumService->getTransactionBlock(
                            $order->chain, $order->payment_tx_hash
                        );

                        if (!$txBlock) continue;

                        if ($order->chain === 'TRC20') {
                            try {
                                $tx = $tatumService->getTronTransaction($order->payment_tx_hash);
                                if (!$tatumService->isTronTxSuccess($tx)) {
                                    $order->update(['status' => 'failed']);
                                    continue;
                                }
                            } catch (\Exception $e) {
                                continue;
                            }
                        }

                        $confirmations = $walletService->getConfirmations(
                            $order->chain, $order->payment_tx_hash, $txBlock
                        );

                        $order->update([
                            'payment_confirmations' => $confirmations,
                            'payment_block_number'  => $txBlock,
                            'status'                => 'confirming',
                        ]);

                        \App\Models\BlockchainTransaction::where('payment_order_id', $order->id)
                            ->where('tx_type', 'customer_payment')
                            ->update([
                                'confirmations' => $confirmations,
                                'block_number'  => $txBlock,
                                'status'        => 'confirming',
                            ]);

                        if ($confirmations >= $order->required_confirmations) {
                            $paymentService->handlePaymentConfirmed($order);
                        }

                    } catch (\Exception $e) {
                        Log::error("Confirmation check failed #{$order->id}: " . $e->getMessage());
                    }
                }
            });
    }

    // ─── Check Payout Confirmations ──────────────────────────

    private function checkPayoutConfirmations(): void
    {
        $payouts = \App\Models\Payout::where('status', 'in_transit')
            ->whereIn('currency', ['USDT', 'BNB', 'TRX', 'ETH'])
            ->whereNotNull('chain')
            ->get();

        $walletService = app(\App\Services\WalletService::class);
        $payoutService = app(\App\Services\PayoutService::class);
        $tatumService  = app(\App\Services\TatumService::class);

        foreach ($payouts as $payout) {
            try {
                $btx = \App\Models\BlockchainTransaction::where('payout_id', $payout->id)
                    ->where('tx_type', 'payout_to_merchant')
                    ->whereIn('status', ['broadcasting', 'confirming'])
                    ->first();

                if (!$btx) continue;

                // Resolve KMS reference → txId
                if ($btx->tx_hash === null && $btx->kms_tx_ref) {
                    $status = $tatumService->getKmsTransactionStatus($btx->kms_tx_ref);
                    if ($status['completed'] && $status['tx_id']) {
                        $btx->update([
                            'tx_hash' => $status['tx_id'],
                            'status'  => 'confirming',
                        ]);
                    } else {
                        $btx->retry_count = (int) $btx->retry_count + 1;
                        $btx->error_message = 'KMS transaction did not produce a broadcast tx id';
                        $btx->save();

                        if ($btx->retry_count >= 3) {
                            $payoutService->escalatePayoutMonitoringFailure(
                                $payout,
                                $btx,
                                'KMS transaction did not produce a broadcast tx id after repeated polling'
                            );
                        }
                    }
                    continue;
                }

                if (!$btx->tx_hash) continue;

                $txState = $tatumService->inspectTransactionState($payout->chain, $btx->tx_hash);
                $txStateName = $txState['state'] ?? 'pending';

                if (in_array($txStateName, ['dropped', 'reorged', 'reverted'], true)) {
                    $payoutService->handleTransactionMonitoringOutcome($payout, $btx, $txState);
                    continue;
                }

                if ($txStateName === 'ambiguous') {
                    $btx->retry_count = (int) $btx->retry_count + 1;
                    $btx->error_message = $txState['reason'] ?? 'Transaction outcome could not be determined reliably';
                    $btx->save();

                    if ($btx->retry_count >= 3) {
                        $payoutService->handleTransactionMonitoringOutcome($payout, $btx, $txState);
                    }
                    continue;
                }

                $txBlock = $txState['block_number'] ?? $tatumService->getTransactionBlock($payout->chain, $btx->tx_hash);
                if (!$txBlock) {
                    $btx->retry_count = (int) $btx->retry_count + 1;
                    $btx->error_message = $txState['reason'] ?? 'Transaction not found or still pending on-chain';
                    $btx->save();

                    if ($btx->retry_count >= 3) {
                        $payoutService->handleTransactionMonitoringOutcome($payout, $btx, [
                            'state' => 'ambiguous',
                            'reason' => $txState['reason'] ?? 'Transaction lookup did not return a block number after repeated polling',
                        ]);
                    }
                    continue;
                }

                $confirmations = $walletService->getConfirmations(
                    $payout->chain, $btx->tx_hash, $txBlock
                );

                $btx->update([
                    'confirmations' => $confirmations,
                    'block_number'  => $txBlock,
                    'status'        => 'confirming',
                ]);

                if ($confirmations >= $btx->required_confirmations) {
                    $payoutService->completePayout($payout, $btx->tx_hash);
                }

            } catch (\Exception $e) {
                Log::error("Payout confirmation check failed #{$payout->id}: " . $e->getMessage());
            }
        }
    }

    // ─── Retry Failed Payouts ─────────────────────────────────

    private function retryFailedPayouts(): void
    {
        $payoutService = app(\App\Services\PayoutService::class);

        // FIX: Use chunkById to avoid loading all records into memory
        \App\Models\Payout::where('status', 'failed')
            ->whereRaw('retry_count < max_retries')
            ->where('next_retry_at', '<=', now())
            ->chunkById(50, function ($payouts) use ($payoutService) {
                foreach ($payouts as $payout) {
                    try {
                        $payoutService->processPayout($payout);
                    } catch (\Exception $e) {
                        Log::error("Payout retry failed #{$payout->id}: " . $e->getMessage());
                    }
                }
            });
    }

    // ─── Indpay status polling ─────────────────────────────────

    private function pollIndpayTransactions(): void
    {
        $payins = app(\App\Services\IndpayPaymentService::class);
        $payouts = app(\App\Services\PayoutService::class);

        \App\Models\PaymentOrder::where('inr_provider', 'indpay')
            ->whereIn('status', ['awaiting_payment', 'detecting', 'confirming'])
            ->where('expires_at', '>', now())->orderBy('id')->limit(50)->get()
            ->each(function ($order) use ($payins) {
                try { $payins->verifyAndCredit($order); }
                catch (\Throwable $e) { Log::warning("Indpay payin poll failed #{$order->id}: " . $e->getMessage()); }
            });

        \App\Models\Payout::where('currency', 'INR')->where('inr_provider', 'indpay')
            ->whereIn('status', ['processing', 'in_transit'])->orderBy('id')->limit(50)->get()
            ->each(function ($payout) use ($payouts) {
                try { $payouts->verifyIndpayPayout($payout); }
                catch (\Throwable $e) { Log::warning("Indpay payout poll failed #{$payout->id}: " . $e->getMessage()); }
            });
    }

    /** Aggregate provider balance is a discrepancy signal only, never a credit instruction. */
    private function reconcileIndpayBalance(): void
    {
        try {
            $result = app(\App\Services\IndpayService::class)->balance();
            if (!in_array(strtolower((string) ($result['status'] ?? '')), ['true', 'success'], true)) {
                throw new \RuntimeException('Indpay returned unsuccessful balance response');
            }
            Log::info('Indpay aggregate balance reconciled', [
                'payin_balance' => $result['payin_balance'] ?? null,
                'payin_intent_balance' => $result['payin_intent_balance'] ?? null,
                'payout_balance' => $result['payout_balance'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Indpay balance reconciliation failed: ' . $e->getMessage());
        }
    }

    // ─── Retry Failed Webhooks ────────────────────────────────

    private function retryFailedWebhooks(): void
    {
        $logs = \App\Models\WebhookLog::where('status', 'failed')
            ->where('attempt_number', '<', 5)
            ->where('next_retry_at', '<=', now())
            ->get();

        foreach ($logs as $log) {
            \App\Jobs\SendMerchantWebhook::dispatch($log->id)
                ->onQueue('webhooks');
        }
    }

    // ─── Expire Payment Orders ────────────────────────────────

    private function expirePaymentOrders(): void
    {
        $paymentService = app(\App\Services\PaymentService::class);

        // FIX: Use chunkById
        \App\Models\PaymentOrder::whereIn('status', ['created', 'awaiting_payment'])
            ->where('expires_at', '<', now())
            ->chunkById(50, function ($orders) use ($paymentService) {
                foreach ($orders as $order) {
                    try {
                        $paymentService->expireOrder($order);
                    } catch (\Exception $e) {
                        Log::error("Order expiry failed #{$order->id}: " . $e->getMessage());
                    }
                }
            });
    }

    // ─── Check HD Addresses ───────────────────────────────────

    private function checkAndSweepHdAddresses(): void
    {
        $addresses = \App\Models\HdDepositAddress::where('status', 'active')
            ->whereHas('paymentOrder', function ($q) {
                $q->whereIn('status', ['confirmed', 'sweeping']);
            })->get();

        $tatumService = app(\App\Services\TatumService::class);
        $threshold    = (string) \App\Models\SystemSetting::get('sweep_threshold_usdt', 5);

        foreach ($addresses as $address) {
            try {
                $balance = $tatumService->getUsdtBalance(
                    $address->chain, $address->address
                );

                // FIX: Use BCMath comparison instead of float
                if (bccomp($balance, $threshold, 6) >= 0) {
                    \App\Jobs\SweepHdToMain::dispatch($address->payment_order_id)
                        ->onQueue('sweeps');
                }
            } catch (\Exception $e) {
                Log::error("HD address check failed #{$address->id}: " . $e->getMessage());
            }
        }
    }

    // ─── Reconcile Balances ───────────────────────────────────

    private function reconcileBalances(): void
    {
        $mainWallets  = \App\Models\MainWallet::where('status', 'active')->get();
        $tatumService = app(\App\Services\TatumService::class);
        $notifService = app(\App\Services\NotificationService::class);

        foreach ($mainWallets as $wallet) {
            try {
                $onChainBalance = $tatumService->getUsdtBalance(
                    $wallet->chain, $wallet->address
                );

                $expected = \App\Models\MerchantMainWalletAssignment::where('main_wallet_id', $wallet->id)
                    ->where('is_active', true)
                    ->join('merchant_settlement_wallets as msw',
                        'merchant_main_wallet_assignments.merchant_id', '=', 'msw.merchant_id')
                    ->selectRaw('SUM(msw.usdt_available + msw.usdt_pending + msw.usdt_locked) as total')
                    ->value('total') ?? '0';

                $onChainStr  = MoneyService::formatToDecimals($onChainBalance, 6);
                $expectedStr = MoneyService::formatToDecimals($expected, 6);
                $diffStr     = MoneyService::sub($onChainStr, $expectedStr, 6);

                // FIX: Use absolute comparison via BCMath
                $absDiff = ltrim($diffStr, '-');
                if (bccomp($absDiff, '0.001000', 6) > 0) {
                    Log::warning("Balance discrepancy on main wallet #{$wallet->id}", [
                        'on_chain' => $onChainStr,
                        'expected' => $expectedStr,
                        'diff'     => $diffStr,
                        'chain'    => $wallet->chain,
                    ]);

                    $notifService->alertAdmin(
                        "Balance Discrepancy — Main Wallet #{$wallet->id}",
                        "Chain: {$wallet->chain}\n" .
                        "On-chain: {$onChainStr} USDT\n" .
                        "Expected: {$expectedStr} USDT\n" .
                        "Difference: {$diffStr} USDT\n\n" .
                        "Please investigate immediately."
                    );
                }

                $wallet->update([
                    'cached_usdt_balance' => $onChainStr,
                    'balance_updated_at'  => now(),
                ]);

            } catch (\Exception $e) {
                Log::error("Reconciliation failed #{$wallet->id}: " . $e->getMessage());
            }
        }
    }

    // ─── Monitor Gas Wallets ──────────────────────────────────

    private function monitorGasWallets(): void
    {
        $gasWallets   = \App\Models\GasWallet::where('is_active', true)->get();
        $tatumService = app(\App\Services\TatumService::class);
        $notifService = app(\App\Services\NotificationService::class);

        foreach ($gasWallets as $wallet) {
            try {
                $balance = $tatumService->getNativeBalance($wallet->chain, $wallet->address);

                $wallet->update([
                    'cached_native_balance' => $balance,
                    'balance_updated_at'    => now(),
                ]);

                if ($wallet->isBalanceLow()) {
                    $notifService->alertAdmin(
                        "Gas Wallet Low — {$wallet->chain}",
                        "Chain: {$wallet->chain}\n" .
                        "Balance: {$balance} {$wallet->native_token}\n" .
                        "Threshold: {$wallet->low_balance_alert_threshold}\n\n" .
                        "Sweeps will fail without gas. Top up immediately."
                    );
                }
            } catch (\Exception $e) {
                Log::error("Gas wallet monitor failed #{$wallet->id}: " . $e->getMessage());
            }
        }
    }

    // ─── Monitor Treasury Wallets ─────────────────────────────

    private function monitorTreasuryWallets(): void
    {
        $treasuryWallets = \App\Models\TreasuryWallet::where('is_active', true)->get();
        $tatumService    = app(\App\Services\TatumService::class);
        $notifService    = app(\App\Services\NotificationService::class);

        foreach ($treasuryWallets as $wallet) {
            try {
                $balance = $tatumService->getUsdtBalance($wallet->chain, $wallet->address);

                $wallet->update([
                    'cached_usdt_balance' => $balance,
                    'balance_updated_at'  => now(),
                ]);

                if ($wallet->isBalanceLow()) {
                    $notifService->alertAdmin(
                        "Treasury Wallet Low — {$wallet->chain}",
                        "Chain: {$wallet->chain}\n" .
                        "Balance: {$balance} USDT\n" .
                        "Threshold: {$wallet->low_balance_alert_usdt} USDT\n\n" .
                        "INR→USDT conversions may fail."
                    );
                }
            } catch (\Exception $e) {
                Log::error("Treasury monitor failed #{$wallet->id}: " . $e->getMessage());
            }
        }
    }

    // ─── Weekly Fee Sweep ─────────────────────────────────────

    private function sweepFeesToTreasury(): void
    {
        $mainWallets  = \App\Models\MainWallet::where('status', 'active')->get();
        $sweepService = app(\App\Services\SweepService::class);

        foreach ($mainWallets as $wallet) {
            try {
                if ($wallet->shouldSweepFees()) {
                    $sweepService->sweepFeesToTreasury($wallet->id);
                }
            } catch (\Exception $e) {
                Log::error("Weekly fee sweep failed #{$wallet->id}: " . $e->getMessage());
            }
        }
    }

    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');
        require base_path('routes/console.php');
    }
}