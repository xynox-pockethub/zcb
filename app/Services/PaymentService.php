<?php
// app/Services/PaymentService.php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\CreditBatch;
use App\Models\CreditQueue;
use App\Models\MainWallet;
use App\Models\Merchant;
use App\Models\MerchantSettlementWallet;
use App\Models\PaymentOrder;
use App\Models\SystemSetting;
use App\Jobs\SweepHdToMain;
use App\Support\LogSanitizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(
        private WalletService           $walletService,
        private CreditQueueService      $creditQueue,
        private WebhookService          $webhook,
        private NotificationService     $notification,
        private FeeService              $feeService,
        private PartialPaymentService   $partialPaymentService,
        private SettlementTimingService $settlementTimingService,
        private IndpayPaymentService    $indpayPaymentService
    ) {}

    // ═══════════════════════════════════════════════════════════
    // CREATE PAYMENT ORDER
    // ═══════════════════════════════════════════════════════════

    /**
     * Unified payment order creation.
     * Routes to USDT or native coin flow based on currency.
     *
     * Feature 3: Supports BNB, TRX, ETH in addition to USDT.
     */
    public function createUsdtOrder(Merchant $merchant, array $data): PaymentOrder
    {
        $currency = strtoupper($data['currency'] ?? 'USDT');

        // INR is a provider-backed payment flow, not a blockchain/USDT order.
        if ($currency === 'INR') {
            return $this->indpayPaymentService->createPayin($merchant, $data, 'gateway');
        }

        if (TatumService::isNativeCoin($currency)) {
            return $this->createNativeCoinOrder($merchant, $data);
        }

        return $this->createStablecoinOrder($merchant, $data);
    }

    // ─── USDT Payment Order ───────────────────────────────────

    private function createStablecoinOrder(Merchant $merchant, array $data): PaymentOrder
    {
        $chain    = $data['chain'];
        $feePct   = (float) $merchant->fee_usdt_in_usdt_out;
        $decimals = 6;

        $requested      = MoneyService::formatToDecimals($data['amount'], $decimals);
        $gasFee         = MoneyService::formatToDecimals(
            $this->walletService->calculateGasFee($chain), $decimals
        );
        $feeAmount      = MoneyService::percent($requested, $feePct, $decimals);
        $netAmount      = MoneyService::sub($requested, $feeAmount, $decimals);
        $totalPayAmount = MoneyService::add($requested, $gasFee, $decimals);
        $requiredConf   = $this->walletService->getRequiredConfirmations($chain, 'USDT');
        $expiryMinutes  = SystemSetting::get('payment_expiry_minutes', 30);

        $order = DB::transaction(function () use (
            $merchant, $data, $chain, $gasFee,
            $feePct, $feeAmount, $netAmount,
            $totalPayAmount, $requiredConf, $expiryMinutes
        ) {
            $order = PaymentOrder::create([
                'uuid'                    => Str::uuid(),
                'merchant_id'             => $merchant->id,
                'service_type'            => 'usdt_gateway',
                'merchant_order_id'       => $data['order_id'],
                'currency'                => 'USDT',
                'chain'                   => $chain,
                'token_type'              => 'stablecoin',
                'requested_amount'        => $requested,
                'gas_fee_usdt'            => $gasFee,
                'total_pay_amount'        => $totalPayAmount,
                'platform_fee_percentage' => $feePct,
                'platform_fee_amount'     => $feeAmount,
                'net_merchant_amount'     => $netAmount,
                'required_confirmations'  => $requiredConf,
                'sweep_status'            => 'pending',
                'status'                  => 'awaiting_payment',
                'expires_at'              => now()->addMinutes($expiryMinutes),
                'customer_email'          => $data['customer_email'] ?? null,
                'customer_name'           => $data['customer_name'] ?? null,
                'customer_phone'          => $data['customer_phone'] ?? null,
                'description'             => $data['description'] ?? null,
                'callback_url'            => $data['callback_url'] ?? null,
                'metadata'                => $data['metadata'] ?? null,
                'created_via'             => $data['created_via'] ?? 'api',
            ]);

            $hdAddress = $this->walletService->generateDepositAddress(
                $merchant->id, $chain, $order->id, 'USDT'
            );

            $order->update([
                'deposit_address' => $hdAddress->address,
                'hd_address_id'   => $hdAddress->id,
            ]);

            return $order;
        });

        Log::info('USDT payment order created', LogSanitizer::sanitize([
            'order_id' => $order->uuid,
            'merchant' => $merchant->id,
            'chain'    => $chain,
            'amount'   => $totalPayAmount,
        ]));

        return $order->fresh();
    }

    // ─── Feature 3: Native Coin Payment Order ─────────────────

    /**
     * Create a native coin payment order (BNB, TRX, ETH).
     *
     * Key differences from USDT:
     * 1. No separate gas fee — native coin IS the payment token
     * 2. total_pay_amount = requested_amount (no gas added)
     * 3. Subscription type: ADDRESS_TRANSACTION (not ADDRESS_EVENT)
     * 4. Sweep: send native token directly (not sendUsdt)
     * 5. No gas wallet needed for sweep — keep small reserve instead
     * 6. Settlement in native coin currency (BNB/TRX/ETH columns)
     * 7. Fee percentage from system settings (fee_bnb_gateway etc)
     */
    private function createNativeCoinOrder(Merchant $merchant, array $data): PaymentOrder
    {
        $currency = strtoupper($data['currency']); // BNB, TRX, ETH
        $chain    = $data['chain'];                // BEP20, TRC20, ERC20
        $decimals = $this->getTokenDecimals($currency);

        // Fee percentage from system settings
        $feePctKey = 'fee_' . strtolower($currency) . '_gateway';
        $feePct    = (float) SystemSetting::get($feePctKey, 1.0);

        $requested      = MoneyService::formatToDecimals($data['amount'], $decimals);
        $feeAmount      = MoneyService::percent($requested, $feePct, $decimals);
        $netAmount      = MoneyService::sub($requested, $feeAmount, $decimals);
        // No gas fee for native coins — customer pays exactly requested amount
        $totalPayAmount = $requested;
        $requiredConf   = $this->walletService->getRequiredConfirmations($chain, $currency);
        $expiryMinutes  = SystemSetting::get('payment_expiry_minutes', 30);

        // Validate native coin gateway is enabled
        $enabledKey = strtolower($currency) . '_gateway_enabled';
        if (!SystemSetting::get($enabledKey, true)) {
            throw new \InvalidArgumentException(
                "{$currency} payments are currently disabled"
            );
        }

        $order = DB::transaction(function () use (
            $merchant, $data, $chain, $currency, $decimals,
            $feePct, $feeAmount, $netAmount,
            $requested, $totalPayAmount, $requiredConf, $expiryMinutes
        ) {
            $order = PaymentOrder::create([
                'uuid'                    => Str::uuid(),
                'merchant_id'             => $merchant->id,
                'service_type'            => 'native_coin_gateway',
                'merchant_order_id'       => $data['order_id'],
                'currency'                => $currency,
                'chain'                   => $chain,
                'token_type'              => 'native_coin',
                'requested_amount'        => $requested,
                'gas_fee_usdt'            => '0.000000', // No gas fee for native
                'total_pay_amount'        => $totalPayAmount,
                'platform_fee_percentage' => $feePct,
                'platform_fee_amount'     => $feeAmount,
                'net_merchant_amount'     => $netAmount,
                'native_amount'           => $requested, // Store in native column too
                'required_confirmations'  => $requiredConf,
                'sweep_status'            => 'pending',
                'status'                  => 'awaiting_payment',
                'expires_at'              => now()->addMinutes($expiryMinutes),
                'customer_email'          => $data['customer_email'] ?? null,
                'customer_name'           => $data['customer_name'] ?? null,
                'customer_phone'          => $data['customer_phone'] ?? null,
                'description'             => $data['description'] ?? null,
                'callback_url'            => $data['callback_url'] ?? null,
                'metadata'                => $data['metadata'] ?? null,
                'created_via'             => $data['created_via'] ?? 'api',
            ]);

            // Generate HD address with native coin subscription
            $hdAddress = $this->walletService->generateDepositAddress(
                $merchant->id, $chain, $order->id, $currency
            );

            $order->update([
                'deposit_address' => $hdAddress->address,
                'hd_address_id'   => $hdAddress->id,
            ]);

            return $order;
        });

        Log::info('Native coin payment order created', LogSanitizer::sanitize([
            'order_id' => $order->uuid,
            'merchant' => $merchant->id,
            'currency' => $currency,
            'chain'    => $chain,
            'amount'   => $totalPayAmount,
        ]));

        return $order->fresh();
    }

    // ═══════════════════════════════════════════════════════════
    // HANDLE PAYMENT DETECTED
    // ═══════════════════════════════════════════════════════════

    /**
     * Feature 3: Updated to handle native coin decimals.
     * Native coins have different decimal places (BNB/ETH=18, TRX=6).
     */
    public function handlePaymentDetected(
        PaymentOrder $order,
        string       $txHash,
        string       $receivedAmount,
        int          $blockNumber
    ): void {
        // Get correct decimals for this order's currency
        $decimals = $order->getTokenDecimals();

        $tolerancePct = SystemSetting::get('underpayment_tolerance_pct', 0.5);
        $factor       = MoneyService::sub(
            '1',
            MoneyService::div((string) $tolerancePct, '100', 8),
            8
        );
        $minRequired = MoneyService::mul(
            (string) $order->total_pay_amount,
            $factor,
            $decimals
        );
        $receivedStr = MoneyService::formatToDecimals($receivedAmount, $decimals);

        if (bccomp($receivedStr, $minRequired, $decimals) < 0) {
            $this->partialPaymentService->handlePartialPayment(
                $order, $txHash, $receivedAmount
            );
            return;
        }

        DB::transaction(function () use ($order, $txHash, $receivedStr, $blockNumber, $decimals) {

            $lockedOrder = PaymentOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder) {
                Log::warning('handlePaymentDetected: order not found',
                    LogSanitizer::sanitize(['order_id' => $order->id])
                );
                return;
            }

            if (in_array($lockedOrder->status, [
                'detecting', 'confirmed', 'sweeping',
                'completed', 'failed', 'expired', 'late_payment',
            ])) {
                Log::info('handlePaymentDetected: already processing',
                    LogSanitizer::sanitize([
                        'order_id' => $lockedOrder->uuid,
                        'status'   => $lockedOrder->status,
                    ])
                );
                return;
            }

            $lockedOrder->update([
                'status'                => 'detecting',
                'received_amount'       => $receivedStr,
                'payment_tx_hash'       => $txHash,
                'payment_block_number'  => $blockNumber,
                'payment_confirmations' => 1,
            ]);

            // Create blockchain transaction
            try {
                BlockchainTransaction::create([
                    'uuid'                   => Str::uuid(),
                    'payment_order_id'       => $lockedOrder->id,
                    'merchant_id'            => $lockedOrder->merchant_id,
                    'tx_type'                => 'customer_payment',
                    'chain'                  => $lockedOrder->chain,
                    'token'                  => $lockedOrder->currency, // USDT, BNB, TRX, ETH
                    'from_address'           => 'unknown',
                    'to_address'             => $lockedOrder->deposit_address,
                    'amount'                 => $receivedStr,
                    'tx_hash'                => $txHash,
                    'block_number'           => $blockNumber,
                    'confirmations'          => 1,
                    'required_confirmations' => $lockedOrder->required_confirmations,
                    'status'                 => 'confirming',
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() !== '23000') throw $e;
                Log::info('handlePaymentDetected: duplicate tx_hash ignored',
                    LogSanitizer::sanitize(['tx_hash' => $txHash])
                );
            }

            // Update merchant pending balance
            // Feature 3: Use correct currency field
            $currency  = strtolower($lockedOrder->currency);
            $pendField = "{$currency}_pending";

            DB::statement(
                "UPDATE merchant_settlement_wallets
                 SET {$pendField} = {$pendField} + ?
                 WHERE merchant_id = ?",
                [
                    MoneyService::formatToDecimals($lockedOrder->net_merchant_amount, $decimals),
                    $lockedOrder->merchant_id,
                ]
            );
        });

        $this->webhook->dispatch($order->merchant_id, 'payment.detecting', [
            'payment_id'      => $order->uuid,
            'order_id'        => $order->merchant_order_id,
            'currency'        => $order->currency,
            'tx_hash'         => $txHash,
            'amount_received' => $receivedStr,
            'confirmations'   => 1,
            'required'        => $order->required_confirmations,
            'chain'           => $order->chain,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // HANDLE PAYMENT CONFIRMED
    // ═══════════════════════════════════════════════════════════

    /**
     * Feature 3: Updated to handle native coin settlement.
     * Settlement goes into bnb/trx/eth available column.
     */
    public function handlePaymentConfirmed(PaymentOrder $order): void
    {
        $orderIdToSweep = null;

        DB::transaction(function () use ($order, &$orderIdToSweep) {

            $lockedOrder = PaymentOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder) {
                Log::warning('handlePaymentConfirmed: order not found',
                    LogSanitizer::sanitize(['order_id' => $order->id])
                );
                return;
            }

            if (in_array($lockedOrder->status, [
                'completed', 'failed', 'expired', 'late_payment'
            ])) {
                Log::warning('handlePaymentConfirmed: already finalized',
                    LogSanitizer::sanitize([
                        'order_id' => $lockedOrder->uuid,
                        'status'   => $lockedOrder->status,
                    ])
                );
                return;
            }

            if ($lockedOrder->isExpired()) {
                $this->handleLatePayment(
                    $lockedOrder,
                    $lockedOrder->payment_tx_hash ?? '',
                    (string) ($lockedOrder->received_amount ?? '0')
                );
                return;
            }

            $lockedOrder->update([
                'status'               => 'confirmed',
                'payment_confirmed_at' => now(),
            ]);

            // Generate invoice number
            $lockedOrder->generateInvoiceNumber();

            BlockchainTransaction::where('payment_order_id', $lockedOrder->id)
                ->where('tx_type', 'customer_payment')
                ->update([
                    'status'       => 'confirmed',
                    'confirmed_at' => now(),
                ]);

            // Settlement batch
            $batchWindow = $this->settlementTimingService->calculateBatchWindow(
                $lockedOrder->merchant_id, $lockedOrder->currency, now()
            );

            $creditBatch = CreditBatch::firstOrCreate(
                [
                    'merchant_id'  => $lockedOrder->merchant_id,
                    'currency'     => $lockedOrder->currency,
                    'batch_window' => $batchWindow,
                ],
                [
                    'uuid'         => Str::uuid(),
                    'timing_type'  => $this->settlementTimingService->getTimingType(
                        $lockedOrder->merchant_id, $lockedOrder->currency
                    ),
                    'status'       => 'pending',
                    'total_amount' => '0',
                ]
            );

            $creditQueueEntry = CreditQueue::create([
                'uuid'                 => Str::uuid(),
                'merchant_id'          => $lockedOrder->merchant_id,
                'payment_order_id'     => $lockedOrder->id,
                'currency'             => $lockedOrder->currency,
                'amount'               => $lockedOrder->net_merchant_amount,
                'payment_confirmed_at' => now(),
                'credit_after'         => $batchWindow,
                'batch_window'         => $batchWindow,
                'timing_type'          => $this->settlementTimingService->getTimingType(
                    $lockedOrder->merchant_id, $lockedOrder->currency
                ),
                'timing_config'        => $this->settlementTimingService->getTimingConfig(
                    $lockedOrder->merchant_id, $lockedOrder->currency
                ),
                'status'               => 'waiting',
            ]);

            $creditBatch->increment('payment_count');

            $decimals = $lockedOrder->getTokenDecimals();
            DB::statement(
                'UPDATE credit_batches SET total_amount = total_amount + ? WHERE id = ?',
                [
                    MoneyService::formatToDecimals($lockedOrder->net_merchant_amount, $decimals),
                    $creditBatch->id,
                ]
            );

            $this->feeService->recordFees($lockedOrder);

            $lockedOrder->update([
                'status'          => 'sweeping',
                'sweep_status'    => 'pending',
                'credit_queue_id' => $creditQueueEntry->id,
            ]);

            $orderIdToSweep = $lockedOrder->id;

            $this->webhook->dispatch($lockedOrder->merchant_id, 'payment.confirmed', [
                'payment_id'   => $lockedOrder->uuid,
                'order_id'     => $lockedOrder->merchant_order_id,
                'currency'     => $lockedOrder->currency,
                'amount'       => $lockedOrder->requested_amount,
                'net_amount'   => $lockedOrder->net_merchant_amount,
                'platform_fee' => $lockedOrder->platform_fee_amount,
                'gas_fee'      => $lockedOrder->gas_fee_usdt,
                'chain'        => $lockedOrder->chain,
                'tx_hash'      => $lockedOrder->payment_tx_hash,
                'status'       => 'confirmed',
                'credit_at'    => $batchWindow,
            ]);

            $this->notification->send(
                $lockedOrder->merchant_id,
                'payment_received',
                "Payment confirmed: {$lockedOrder->requested_amount} {$lockedOrder->currency} " .
                "(Order: {$lockedOrder->merchant_order_id})"
            );
        });

        if ($orderIdToSweep !== null) {
            SweepHdToMain::dispatch($orderIdToSweep)
                ->onQueue('sweeps')
                ->afterCommit();
        }
    }

    // ═══════════════════════════════════════════════════════════
    // HANDLE PARTIAL PAYMENT
    // ═══════════════════════════════════════════════════════════

    public function handlePartialPayment(
        PaymentOrder $order,
        string       $txHash,
        string       $received
    ): void {
        $this->partialPaymentService->handlePartialPayment($order, $txHash, $received);
    }

    public function acceptPartialPayment(PaymentOrder $order): void
    {
        $this->partialPaymentService->acceptPartialPayment($order, $this);
    }

    // ═══════════════════════════════════════════════════════════
    // HANDLE LATE PAYMENT
    // ═══════════════════════════════════════════════════════════

    public function handleLatePayment(
        PaymentOrder $order,
        string       $txHash,
        string       $received
    ): void {
        DB::transaction(function () use ($order, $txHash, $received) {
            $lockedOrder = PaymentOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder) return;

            if ($lockedOrder->status === 'late_payment') {
                Log::info('handleLatePayment: already marked',
                    LogSanitizer::sanitize(['order_id' => $lockedOrder->uuid])
                );
                return;
            }

            $lockedOrder->update([
                'status'          => 'late_payment',
                'is_late_payment' => true,
                'received_amount' => $received,
                'payment_tx_hash' => $txHash,
            ]);
        });

        $this->webhook->dispatch($order->merchant_id, 'payment.late', [
            'payment_id'  => $order->uuid,
            'order_id'    => $order->merchant_order_id,
            'currency'    => $order->currency,
            'amount'      => $received,
            'tx_hash'     => $txHash,
            'expired_at'  => $order->expires_at,
            'received_at' => now(),
        ]);

        Log::warning('Late payment received', LogSanitizer::sanitize([
            'order_id' => $order->uuid,
            'tx_hash'  => $txHash,
            'received' => $received,
            'currency' => $order->currency,
        ]));
    }

    // ═══════════════════════════════════════════════════════════
    // EXPIRE ORDER
    // ═══════════════════════════════════════════════════════════

    public function expireOrder(PaymentOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $order->update(['status' => 'expired']);

            if ($order->hdAddress) {
                $hdAddress = $order->hdAddress;
                $hdAddress->update([
                    'status'         => 'expired',
                    'deactivated_at' => now(),
                ]);

                if ($hdAddress->tatum_subscription_id) {
                    app(WalletService::class)->cancelDepositSubscription($hdAddress);
                }

                if ($hdAddress->main_wallet_id) {
                    MainWallet::where('id', $hdAddress->main_wallet_id)
                        ->decrement('pending_sweep_in_count');
                }
            }
        });

        $this->webhook->dispatch($order->merchant_id, 'payment.expired', [
            'payment_id' => $order->uuid,
            'order_id'   => $order->merchant_order_id,
            'currency'   => $order->currency,
            'expired_at' => $order->expires_at,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // HELPERS
    // ═══════════════════════════════════════════════════════════

    private function getTokenDecimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> 6,
            'INR'        => 2,
            default      => 6,
        };
    }
}