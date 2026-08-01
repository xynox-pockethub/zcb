<?php
// app/Jobs/ConfirmTransaction.php

namespace App\Jobs;

use App\Models\BlockchainTransaction;
use App\Models\HdDepositAddress;
use App\Models\MainWallet;
use App\Models\PaymentOrder;
use App\Services\SweepService;
use App\Services\TatumService;
use App\Services\WalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ConfirmTransaction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 5;
    public int $timeout = 300;

    public function backoff(): array
    {
        return [15, 30, 60, 120, 300];
    }

    public function __construct(
        public readonly string $chain,
        public readonly string $txHash,
        public readonly int    $paymentOrderId,
        public readonly int    $hdAddressId,
        public readonly int    $mainWalletId,
        public readonly string $nextAction      = '',
        public readonly int    $attemptsDone    = 0,
        public readonly int    $maxAttempts     = 180,
        public readonly int    $intervalSeconds = 15,
    ) {}

    public function handle(TatumService $tatum, WalletService $walletService): void
    {
        try {
            $txBlock = $tatum->getTransactionBlock($this->chain, $this->txHash);

            if ($txBlock && $txBlock > 0) {

                // TRON: verify success flag
                if ($this->chain === 'TRC20') {
                    try {
                        $tx = $tatum->getTronTransaction($this->txHash);
                        if (!$tatum->isTronTxSuccess($tx)) {
                            Log::error('ConfirmTransaction: TRON tx failed on-chain', [
                                'tx_hash' => $this->txHash,
                            ]);
                            BlockchainTransaction::where('tx_hash', $this->txHash)
                                ->update(['status' => 'failed']);
                            return;
                        }
                    } catch (\Exception $e) {
                        // Not indexed yet — continue polling
                    }
                }

                // Get order to determine currency for confirmations
                $order        = PaymentOrder::find($this->paymentOrderId);
                $currency     = $order?->currency ?? 'USDT';
                $confirmations= $walletService->getConfirmations(
                    $this->chain, $this->txHash, $txBlock
                );
                $requiredConf = $walletService->getRequiredConfirmations(
                    $this->chain, $currency
                );

                BlockchainTransaction::where('tx_hash', $this->txHash)
                    ->update([
                        'confirmations' => $confirmations,
                        'block_number'  => $txBlock,
                        'status'        => 'confirming',
                    ]);

                if ($confirmations >= $requiredConf) {
                    BlockchainTransaction::where('tx_hash', $this->txHash)
                        ->update([
                            'status'       => 'confirmed',
                            'confirmed_at' => now(),
                        ]);

                    Log::info('ConfirmTransaction: tx confirmed', [
                        'tx_hash'       => $this->txHash,
                        'chain'         => $this->chain,
                        'currency'      => $currency,
                        'confirmations' => $confirmations,
                    ]);

                    $this->handleNextAction($tatum);
                    return;
                }
            }

            // Not yet confirmed — re-queue
            if ($this->attemptsDone < $this->maxAttempts) {
                static::dispatch(
                    $this->chain,
                    $this->txHash,
                    $this->paymentOrderId,
                    $this->hdAddressId,
                    $this->mainWalletId,
                    $this->nextAction,
                    $this->attemptsDone + 1,
                    $this->maxAttempts,
                    $this->intervalSeconds,
                )->delay(now()->addSeconds($this->intervalSeconds))
                 ->onQueue('sweeps');
                return;
            }

            // Timeout
            Log::error('ConfirmTransaction: timed out', [
                'tx_hash'  => $this->txHash,
                'chain'    => $this->chain,
                'attempts' => $this->attemptsDone,
            ]);
            BlockchainTransaction::where('tx_hash', $this->txHash)
                ->update(['status' => 'confirmation_failed']);

        } catch (\Exception $e) {
            Log::error('ConfirmTransaction: exception', [
                'tx_hash' => $this->txHash,
                'error'   => $e->getMessage(),
            ]);

            if ($this->attemptsDone < 5) {
                static::dispatch(
                    $this->chain,
                    $this->txHash,
                    $this->paymentOrderId,
                    $this->hdAddressId,
                    $this->mainWalletId,
                    $this->nextAction,
                    $this->attemptsDone + 1,
                    $this->maxAttempts,
                    $this->intervalSeconds,
                )->delay(now()->addSeconds($this->intervalSeconds))
                 ->onQueue('sweeps');
            }
        }
    }

    // ─── Handle Next Action ───────────────────────────────────

    /**
     * Feature 3: Route to correct sweep based on order currency.
     * after_gas_confirm_sweep → USDT only (gas confirmed → sweep USDT)
     * native_coin_finalize   → Native coin sweep finalization
     */
    private function handleNextAction(TatumService $tatum): void
    {
        if ($this->nextAction === 'after_gas_confirm_sweep') {
            $this->handleAfterGasConfirmSweep($tatum);
            return;
        }

        if ($this->nextAction === 'native_coin_finalize') {
            $this->handleNativeCoinFinalize($tatum);
            return;
        }
    }

    // ─── USDT: After Gas Confirmed → Sweep USDT ───────────────

    private function handleAfterGasConfirmSweep(TatumService $tatum): void
    {
        $order = PaymentOrder::find($this->paymentOrderId);

        // Guard: prevent duplicate sweep
        if (!$order || !in_array($order->sweep_status, ['gas_sent', 'pending'])) {
            Log::info('ConfirmTransaction: USDT sweep already in progress or not needed', [
                'order_id'     => $this->paymentOrderId,
                'sweep_status' => $order?->sweep_status,
            ]);
            return;
        }

        $hdAddress  = HdDepositAddress::find($this->hdAddressId);
        $mainWallet = MainWallet::find($this->mainWalletId);

        if (!$hdAddress || !$mainWallet) {
            Log::error('ConfirmTransaction: missing models for USDT sweep', [
                'order_id'   => $this->paymentOrderId,
                'hd_addr_id' => $this->hdAddressId,
                'main_w_id'  => $this->mainWalletId,
            ]);
            return;
        }

        $hdAddress->loadMissing('masterKey');

        $balance = $tatum->getUsdtBalance($this->chain, $hdAddress->address);
        app(SweepService::class)->sweepUsdt($order, $hdAddress, $mainWallet, $balance);
    }

    // ─── Feature 3: Native Coin — Finalize after Sweep TX confirms

    /**
     * Called after native coin sweep TX confirms on-chain.
     * At this point: sweep is done, just finalize.
     */
    private function handleNativeCoinFinalize(TatumService $tatum): void
    {
        $order = PaymentOrder::find($this->paymentOrderId);

        if (!$order || $order->sweep_status === 'completed') {
            Log::info('ConfirmTransaction: native coin sweep already finalized', [
                'order_id' => $this->paymentOrderId,
            ]);
            return;
        }

        $hdAddress  = HdDepositAddress::find($this->hdAddressId);
        $mainWallet = MainWallet::find($this->mainWalletId);

        if (!$hdAddress || !$mainWallet) {
            Log::error('ConfirmTransaction: missing models for native coin finalize', [
                'order_id'   => $this->paymentOrderId,
                'hd_addr_id' => $this->hdAddressId,
            ]);
            return;
        }

        // Get swept amount from blockchain transaction
        $btx = \App\Models\BlockchainTransaction::where('tx_hash', $this->txHash)
            ->where('payment_order_id', $order->id)
            ->first();

        $sweptAmount = $btx ? (string) $btx->amount : (string) $order->received_amount;

        app(SweepService::class)->finalizeSweep(
            $order,
            $hdAddress,
            $mainWallet,
            $this->txHash,
            $sweptAmount
        );

        Log::info('ConfirmTransaction: native coin finalized', [
            'order_id' => $this->paymentOrderId,
            'currency' => $order->currency,
            'tx_hash'  => $this->txHash,
            'amount'   => $sweptAmount,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::critical('ConfirmTransaction job permanently failed', [
            'tx_hash'  => $this->txHash,
            'chain'    => $this->chain,
            'order_id' => $this->paymentOrderId,
            'error'    => $exception->getMessage(),
        ]);

        BlockchainTransaction::where('tx_hash', $this->txHash)
            ->update(['status' => 'confirmation_failed']);
    }
}