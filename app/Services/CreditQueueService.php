<?php
// app/Services/CreditQueueService.php

namespace App\Services;

use App\Models\CreditBatch;
use App\Models\CreditQueue;
use App\Models\MerchantSettlementWallet;
use App\Models\SettlementWalletLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CreditQueueService
{
    public function __construct(
        private WebhookService      $webhook,
        private NotificationService $notification
    ) {}

    // ─── Process All Due Batches ──────────────────────────────

    public function processDueBatches(): void
    {
        $dueBatches = CreditBatch::where('status', 'pending')
            ->where('batch_window', '<=', now())
            ->get();

        foreach ($dueBatches as $batch) {
            try {
                $this->processBatch($batch);
            } catch (\Exception $e) {
                Log::error("Credit batch #{$batch->id} failed: " . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                ]);
                $batch->update(['status' => 'failed']);
            }
        }
    }

    public function processBatch(CreditBatch $batch): void
    {
        Log::info("Processing credit batch #{$batch->id}", [
            'merchant_id'  => $batch->merchant_id,
            'currency'     => $batch->currency,
            'batch_window' => $batch->batch_window,
            'hold_status'  => $batch->hold_status ?? 'none',
        ]);

        DB::transaction(function () use ($batch) {

            // Lock batch with status check
            $batch = CreditBatch::where('id', $batch->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                Log::info('Batch already processed or locked — skipping');
                return;
            }

            $precision = MerchantSettlementWallet::getDecimals($batch->currency);

            // FIX: If full hold — nothing to credit right now
            if ($batch->hold_status === 'full_hold') {
                Log::info("Credit batch #{$batch->id}: full hold active, skipping credit");
                // Mark completed but do NOT credit merchant
                $batch->update(['status' => 'completed', 'processed_at' => now()]);
                return;
            }

            // Load waiting queue items (on_hold items are excluded automatically)
            $items = CreditQueue::where('merchant_id', $batch->merchant_id)
                ->where('currency', $batch->currency)
                ->where('batch_window', $batch->batch_window)
                ->where('status', 'waiting')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                $batch->update(['status' => 'completed', 'processed_at' => now()]);
                return;
            }

            // Sum items using MoneyService
            $itemsTotalStr = $items->reduce(
                fn($carry, $item) => MoneyService::add($carry, $item->amount, $precision),
                '0'
            );

            // FIX: For PARTIAL hold — deduct held_amount from what gets credited
            // The held portion stays in usdt_pending, only the net gets moved to available
            $heldStr   = MoneyService::formatToDecimals($batch->held_amount ?? '0', $precision);
            $creditStr = MoneyService::sub($itemsTotalStr, $heldStr, $precision);

            // If partial hold reduced credit to zero or below, skip
            if (MoneyService::compare($creditStr, '0', $precision) <= 0) {
                Log::info("Credit batch #{$batch->id}: held amount covers entire batch, nothing to credit");
                $batch->update(['status' => 'completed', 'processed_at' => now()]);
                return;
            }

            $currency   = strtolower($batch->currency);
            $availField = "{$currency}_available";
            $pendField  = "{$currency}_pending";
            $recvField  = "{$currency}_total_received";

            // Lock settlement wallet
            $wallet = MerchantSettlementWallet::where('merchant_id', $batch->merchant_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Read balances BEFORE (strings for precision)
            $balanceBeforeStr = MoneyService::formatToDecimals($wallet->$availField, $precision);
            $pendingStr       = MoneyService::formatToDecimals($wallet->$pendField, $precision);

            // Validate pending covers what we're crediting
            // (held_amount stays in pending, only creditStr moves to available)
            if (MoneyService::compare($pendingStr, $creditStr, $precision) < 0) {
                Log::warning("Pending balance lower than credit amount on batch #{$batch->id}", [
                    'pending'  => $pendingStr,
                    'crediting'=> $creditStr,
                    'held'     => $heldStr,
                ]);
                // Self-correct: use whatever pending is available
                $creditStr = $pendingStr;
            }

            // FIX: Raw DB update for precision
            // Move creditStr from pending → available
            // Held amount STAYS in pending (will be handled by admin later)
            DB::statement(
                "UPDATE merchant_settlement_wallets
                 SET {$availField} = {$availField} + ?,
                     {$pendField}  = {$pendField}  - ?,
                     {$recvField}  = {$recvField}  + ?
                 WHERE id = ?",
                [$creditStr, $creditStr, $creditStr, $wallet->id]
            );

            // Read balance AFTER
            $wallet->refresh();
            $balanceAfterStr = MoneyService::formatToDecimals($wallet->$availField, $precision);

            // Determine release_context if present (persisted by admin on manual release)
            $releaseContext = $batch->release_context ?? null;
            $contextSuffix = '';
            if ($releaseContext && is_array($releaseContext)) {
                // Keep a short JSON snippet for ledger descriptions
                $ctx = array_intersect_key($releaseContext, array_flip(['payout_wallet_id','released_by','reason','released_at']));
                $contextSuffix = ' | release_context: ' . json_encode($ctx);
            }

            // Ledger entry for the credit
            SettlementWalletLedger::create([
                'merchant_id'    => $batch->merchant_id,
                'currency'       => $batch->currency,
                'entry_type'     => 'credit_payment',
                'amount'         => $creditStr,
                'balance_before' => $balanceBeforeStr,
                'balance_after'  => $balanceAfterStr,
                'reference_type' => 'credit_batch',
                'reference_id'   => $batch->id,
                'description'    => "Batch credit: {$items->count()} payment(s)" .
                    ($heldStr !== '0' ? " (held: {$heldStr} {$batch->currency})" : '') . $contextSuffix,
                'created_by'     => 'system',
            ]);

            // If there was a partial hold — create ledger entry for held portion
            if (MoneyService::compare($heldStr, '0', $precision) > 0) {
                $wallet->refresh();
                $pendBefore = MoneyService::formatToDecimals($wallet->$pendField, $precision);

                // Include release_context in held ledger description if present
                $holdDesc = "Settlement hold applied by admin: {$batch->hold_reason}";
                if (!empty($contextSuffix)) {
                    $holdDesc .= $contextSuffix;
                }

                SettlementWalletLedger::create([
                    'merchant_id'    => $batch->merchant_id,
                    'currency'       => $batch->currency,
                    'entry_type'     => 'debit_settlement_hold',
                    'amount'         => $heldStr,
                    'balance_before' => $pendBefore,
                    'balance_after'  => $pendBefore, // Still in pending, not moved yet
                    'reference_type' => 'credit_batch',
                    'reference_id'   => $batch->id,
                    'description'    => $holdDesc,
                    'created_by'     => 'system',
                ]);
            }

            // Mark queue items credited
            CreditQueue::whereIn('id', $items->pluck('id'))
                ->update([
                    'status'          => 'credited',
                    'credited_at'     => now(),
                    'credit_batch_id' => $batch->id,
                ]);

            // Mark batch completed
            $batch->update([
                'status'       => 'completed',
                'processed_at' => now(),
            ]);
        });

        // ── Outside transaction: webhook + notification ────────
        $batch->refresh();
        $wallet    = MerchantSettlementWallet::where('merchant_id', $batch->merchant_id)->first();
        $precision = MerchantSettlementWallet::getDecimals($batch->currency);

        // Calculate what was actually credited
        $heldStr   = MoneyService::formatToDecimals($batch->held_amount ?? '0', $precision);
        $totalStr  = MoneyService::formatToDecimals($batch->total_amount, $precision);
        $creditStr = MoneyService::sub($totalStr, $heldStr, $precision);

        // Include release_context in webhook payload if present
        $releaseContext = $batch->release_context ?? null;

        if (MoneyService::compare($creditStr, '0', $precision) > 0) {
            $payload = [
                'batch_window'          => $batch->batch_window,
                'currency'              => $batch->currency,
                'payment_count'         => $batch->payment_count,
                'total_amount'          => $totalStr,
                'credited_amount'       => $creditStr,
                'held_amount'           => $heldStr,
                'new_available_balance' => $wallet?->getAvailable($batch->currency),
            ];

            if ($releaseContext) {
                $payload['release_context'] = $releaseContext;
            }

            $this->webhook->dispatch($batch->merchant_id, 'settlement.credited', $payload);

            $this->notification->send(
                $batch->merchant_id,
                'settlement_credited',
                "{$creditStr} {$batch->currency} credited ({$batch->payment_count} payment(s))"
            );
        }

        Log::info("Credit batch #{$batch->id} completed", [
            'total_amount'  => $totalStr,
            'credited'      => $creditStr,
            'held'          => $heldStr,
            'item_count'    => $batch->payment_count,
        ]);
    }
}