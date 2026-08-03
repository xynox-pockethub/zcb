<?php
// app/Http/Controllers/Admin/SettlementController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditBatch;
use App\Models\CreditQueue;
use App\Models\MerchantSettlementWallet;
use App\Models\PaymentOrder;
use App\Models\SettlementWalletLedger;
use App\Models\TreasuryLedger;
use App\Models\TreasuryWallet;
use App\Services\CreditQueueService;
use App\Services\MoneyService;
use App\Services\SettlementTimingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SettlementController extends Controller
{
    public function __construct(
        private SettlementTimingService $settlementTimingService,
        private CreditQueueService $creditQueueService
    ) {}

    // ═══════════════════════════════════════════════════════════
    // PAYIN — All payment transactions across all merchants
    // ═══════════════════════════════════════════════════════════

    /**
     * GET /admin/payin
     *
     * Shows every payment transaction across all merchants.
     * Full detail: amount breakdown, fees, sweep status, tx hash.
     *
     * Filters: merchant_id, status, chain, currency, date range, order_id
     *
     * Summary stats for filtered period automatically included.
     */
    public function payin(Request $request): JsonResponse
    {
        $request->validate([
            'merchant_id' => ['sometimes', 'integer', 'exists:merchants,id'],
            'status'      => ['sometimes', 'string', 'in:created,awaiting_payment,detecting,confirming,partial,confirmed,sweeping,completed,expired,failed,late_payment'],
            'chain'       => ['sometimes', 'in:BEP20,TRC20,ERC20'],
            'currency'    => ['sometimes', 'in:USDT,INR,BNB,TRX,ETH'],
            'from_date'   => ['sometimes', 'date'],
            'to_date'     => ['sometimes', 'date', 'after_or_equal:from_date'],
            'order_id'    => ['sometimes', 'string', 'max:255'],
            'per_page'    => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // ── Build query ───────────────────────────────────────
        $query = PaymentOrder::with('merchant:id,business_name,email,account_type')
            ->orderByDesc('created_at');

        if ($request->filled('merchant_id')) {
            $query->where('merchant_id', $request->merchant_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('chain')) {
            $query->where('chain', $request->chain);
        }
        if ($request->filled('currency')) {
            $query->where('currency', $request->currency);
        }
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }
        if ($request->filled('order_id')) {
            $query->where('merchant_order_id', $request->order_id);
        }

        $payments = $query->paginate($request->input('per_page', 20));

        // ── Summary for filtered period ───────────────────────
        $summaryQuery = PaymentOrder::when(
            $request->filled('merchant_id'),
            fn($q) => $q->where('merchant_id', $request->merchant_id)
        )->when(
            $request->filled('currency'),
            fn($q) => $q->where('currency', $request->currency)
        )->when(
            $request->filled('chain'),
            fn($q) => $q->where('chain', $request->chain)
        )->when(
            $request->filled('from_date'),
            fn($q) => $q->whereDate('created_at', '>=', $request->from_date)
        )->when(
            $request->filled('to_date'),
            fn($q) => $q->whereDate('created_at', '<=', $request->to_date)
        );

        $summary = (clone $summaryQuery)
            ->selectRaw('
                currency,
                chain,
                COUNT(*) as total_count,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN 1 ELSE 0 END) as confirmed_count,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN requested_amount ELSE 0 END) as confirmed_volume,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN platform_fee_amount ELSE 0 END) as total_platform_fees,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN gas_fee_usdt ELSE 0 END) as total_gas_fees,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN net_merchant_amount ELSE 0 END) as total_net,
                SUM(CASE WHEN status = "partial" THEN 1 ELSE 0 END) as partial_count,
                SUM(CASE WHEN status = "expired" THEN 1 ELSE 0 END) as expired_count,
                SUM(CASE WHEN status = "late_payment" THEN 1 ELSE 0 END) as late_count,
                SUM(CASE WHEN status = "awaiting_payment" THEN 1 ELSE 0 END) as pending_count
            ')
            ->groupBy('currency', 'chain')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'payments'   => $payments->map(fn($p) => $this->formatPayin($p)),
                'pagination' => [
                    'total'        => $payments->total(),
                    'per_page'     => $payments->perPage(),
                    'current_page' => $payments->currentPage(),
                    'last_page'    => $payments->lastPage(),
                ],
                'summary' => $summary->map(fn($s) => [
                    'currency'            => $s->currency,
                    'chain'               => $s->chain,
                    'total_count'         => (int) $s->total_count,
                    'confirmed_count'     => (int) $s->confirmed_count,
                    'pending_count'       => (int) $s->pending_count,
                    'partial_count'       => (int) $s->partial_count,
                    'expired_count'       => (int) $s->expired_count,
                    'late_count'          => (int) $s->late_count,
                    'confirmed_volume'    => MoneyService::formatToDecimals($s->confirmed_volume ?? '0', 6),
                    'total_platform_fees' => MoneyService::formatToDecimals($s->total_platform_fees ?? '0', 6),
                    'total_gas_fees'      => MoneyService::formatToDecimals($s->total_gas_fees ?? '0', 6),
                    'total_net'           => MoneyService::formatToDecimals($s->total_net ?? '0', 6),
                ]),
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // SETTLEMENTS — All credit batches (past + upcoming)
    // ═══════════════════════════════════════════════════════════

    /**
     * GET /admin/settlements
     *
     * Shows all credit batches.
     * Upcoming = batch_window > now AND status = pending
     * Past = batch_window <= now OR status = completed
     *
     * Includes:
     * - Total amount per batch
     * - Held amount (if admin applied hold)
     * - Net settlement (total - held)
     * - Payment count
     * - Hold status
     * - Upcoming totals summary
     */
    public function settlements(Request $request): JsonResponse
    {
        $request->validate([
            'merchant_id' => ['sometimes', 'integer', 'exists:merchants,id'],
            'currency'    => ['sometimes', 'in:USDT,INR,BNB,TRX,ETH'],
            'status'      => ['sometimes', 'in:pending,processing,completed,failed'],
            'hold_status' => ['sometimes', 'in:none,partial_hold,full_hold,released,moved_to_treasury'],
            'upcoming'    => ['sometimes', 'boolean'],
            'from_date'   => ['sometimes', 'date'],
            'to_date'     => ['sometimes', 'date', 'after_or_equal:from_date'],
            'per_page'    => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CreditBatch::with('merchant:id,business_name,email')
            ->orderByDesc('batch_window');

        if ($request->filled('merchant_id')) {
            $query->where('merchant_id', $request->merchant_id);
        }
        if ($request->filled('currency')) {
            $query->where('currency', $request->currency);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('hold_status')) {
            $query->where('hold_status', $request->hold_status);
        }
        if ($request->boolean('upcoming')) {
            $query->where('batch_window', '>', now())
                  ->where('status', 'pending');
        }
        if ($request->filled('from_date')) {
            $query->whereDate('batch_window', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('batch_window', '<=', $request->to_date);
        }

        $batches = $query->paginate($request->input('per_page', 20));

        // ── Upcoming totals summary ───────────────────────────
        $upcoming = CreditBatch::where('status', 'pending')
            ->where('batch_window', '>', now())
            ->selectRaw('
                currency,
                COUNT(*) as batch_count,
                SUM(total_amount) as gross_total,
                SUM(held_amount) as held_total,
                SUM(total_amount - COALESCE(held_amount, 0)) as net_total,
                MIN(batch_window) as next_settlement_at
            ')
            ->groupBy('currency')
            ->get();

        // ── Held amounts summary ──────────────────────────────
        $heldSummary = CreditBatch::whereIn('hold_status', ['partial_hold', 'full_hold'])
            ->where('status', 'pending')
            ->selectRaw('currency, SUM(held_amount) as total_held, COUNT(*) as batch_count')
            ->groupBy('currency')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'batches'     => $batches->map(fn($b) => $this->formatBatch($b)),
                'pagination'  => [
                    'total'        => $batches->total(),
                    'per_page'     => $batches->perPage(),
                    'current_page' => $batches->currentPage(),
                    'last_page'    => $batches->lastPage(),
                ],
                'upcoming_totals' => $upcoming->map(fn($u) => [
                    'currency'          => $u->currency,
                    'batch_count'       => (int) $u->batch_count,
                    'gross_total'       => MoneyService::formatToDecimals($u->gross_total ?? '0', MerchantSettlementWallet::getDecimals($u->currency)),
                    'held_total'        => MoneyService::formatToDecimals($u->held_total ?? '0', MerchantSettlementWallet::getDecimals($u->currency)),
                    'net_total'         => MoneyService::formatToDecimals($u->net_total ?? '0', MerchantSettlementWallet::getDecimals($u->currency)),
                    'next_settlement_at'=> $u->next_settlement_at,
                ]),
                'held_summary' => $heldSummary->map(fn($h) => [
                    'currency'    => $h->currency,
                    'total_held'  => MoneyService::formatToDecimals($h->total_held ?? '0', MerchantSettlementWallet::getDecimals($h->currency)),
                    'batch_count' => (int) $h->batch_count,
                ]),
            ],
        ]);
    }

    // ─── Settlement Detail ────────────────────────────────────

    /**
     * GET /admin/settlements/{batchId}
     *
     * Shows individual payments in a batch + full hold status.
     */
    public function showSettlement(Request $request, string $batchId): JsonResponse
    {
        $batch = CreditBatch::with('merchant:id,business_name,email')
            ->where('uuid', $batchId)
            ->firstOrFail();

        $precision = MerchantSettlementWallet::getDecimals($batch->currency);

        $items = CreditQueue::where('merchant_id', $batch->merchant_id)
            ->where('currency', $batch->currency)
            ->where('batch_window', $batch->batch_window)
            ->with('paymentOrder:id,uuid,merchant_order_id,chain,requested_amount,platform_fee_amount,gas_fee_usdt,payment_tx_hash,status')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'batch'    => $this->formatBatch($batch, true),
                'payments' => $items->map(fn($item) => [
                    'queue_id'       => $item->uuid,
                    'payment_id'     => $item->paymentOrder?->uuid,
                    'order_id'       => $item->paymentOrder?->merchant_order_id,
                    'chain'          => $item->paymentOrder?->chain,
                    'credit_amount'  => MoneyService::formatToDecimals($item->amount, $precision),
                    'gross_amount'   => MoneyService::formatToDecimals($item->paymentOrder?->requested_amount ?? '0', $precision),
                    'platform_fee'   => MoneyService::formatToDecimals($item->paymentOrder?->platform_fee_amount ?? '0', $precision),
                    'gas_fee'        => MoneyService::formatToDecimals($item->paymentOrder?->gas_fee_usdt ?? '0', 6),
                    'tx_hash'        => $item->paymentOrder?->payment_tx_hash,
                    'payment_status' => $item->paymentOrder?->status,
                    'queue_status'   => $item->status,
                    'confirmed_at'   => $item->payment_confirmed_at,
                ]),
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // HOLD — Admin places hold on settlement batch
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /admin/settlements/{batchId}/hold
     *
     * Admin can hold FULL or PARTIAL amount from an UPCOMING batch.
     *
     * Rules:
     * - Only works on pending batches (batch_window > now)
     * - Cannot hold an already-held batch (must release first)
     * - hold_amount null = full hold
     * - hold_amount "5000" = partial hold of that specific amount
     * - Does NOT affect the NEXT settlement batch
     * - Held amount stays in usdt_pending until admin releases or moves to treasury
     *
     * Request:
     * { "hold_amount": null, "reason": "Suspicious activity" }
     * OR
     * { "hold_amount": "5000", "reason": "Compliance review" }
     */
    public function holdSettlement(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'hold_amount' => ['nullable', 'numeric', 'gt:0'],
            'reason'      => ['required', 'string', 'max:500'],
        ]);

        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($request, $batchId, $admin) {

                // Lock batch
                $batch = CreditBatch::where('uuid', $batchId)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->firstOrFail();

                $precision = MerchantSettlementWallet::getDecimals($batch->currency);

                // Guard: batch must be upcoming (not yet due)
                if ($batch->batch_window <= now()) {
                    abort(422, 'Cannot hold a batch that is already due for processing. It may have been processed already.');
                }

                // Guard: already has a hold
                if ($batch->hasHold()) {
                    abort(409, "This batch already has a {$batch->hold_status} applied. Release it first.");
                }

                $totalStr = MoneyService::formatToDecimals($batch->total_amount, $precision);

                // Determine hold amount
                if ($request->filled('hold_amount')) {
                    $holdAmountStr = MoneyService::formatToDecimals($request->hold_amount, $precision);

                    // Cannot exceed total
                    if (MoneyService::compare($holdAmountStr, $totalStr, $precision) > 0) {
                        abort(422, "Hold amount ({$holdAmountStr}) exceeds batch total ({$totalStr})");
                    }

                    $holdStatus = 'partial_hold';
                } else {
                    // Full hold
                    $holdAmountStr = $totalStr;
                    $holdStatus    = 'full_hold';
                }

                // Update batch with hold
                $batch->update([
                    'held_amount'  => $holdAmountStr,
                    'hold_status'  => $holdStatus,
                    'hold_reason'  => $request->reason,
                    'held_by'      => $admin->id,
                    'held_at'      => now(),
                ]);

                // For full hold: mark all queue items as on_hold
                if ($holdStatus === 'full_hold') {
                    CreditQueue::where('merchant_id', $batch->merchant_id)
                        ->where('currency', $batch->currency)
                        ->where('batch_window', $batch->batch_window)
                        ->where('status', 'waiting')
                        ->update([
                            'status'      => 'on_hold',
                            'hold_reason' => $request->reason,
                            'held_by'     => $admin->id,
                        ]);
                }
                // For partial hold: items stay 'waiting'
                // CreditQueueService::processBatch() will deduct held_amount at processing time

                Log::info("Settlement hold applied", [
                    'batch_id'    => $batchId,
                    'hold_status' => $holdStatus,
                    'hold_amount' => $holdAmountStr,
                    'admin_id'    => $admin->id,
                ]);
            });

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Settlement batch not found or not pending'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'CONFLICT', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('settlement_hold_applied', [
            'entity_type' => 'credit_batch',
            'new_values'  => [
                'batch_id'    => $batchId,
                'hold_amount' => $request->hold_amount ?? 'full',
                'reason'      => $request->reason,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Settlement hold applied successfully',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // BANK SETTLEMENT — Admin manually settles INR outside the payout wallet
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /admin/settlements/{batchId}/bank-settlement
     *
     * Placeholder for the bank-settlement workflow.
     * The admin records a manual external-bank release and updates the
     * settlement history without creating a payout-wallet entry.
     */
    public function bankSettlement(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'bank_reference' => ['sometimes', 'string', 'max:255'],
            // Optional freeform metadata to help reconcile external transfers
            'bank_reference_type' => ['sometimes', 'string', 'max:100'],
        ]);

        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($batchId, $admin, $request) {
                $batch = CreditBatch::where('uuid', $batchId)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($batch->currency !== 'INR') {
                    abort(422, 'Bank settlement is currently only defined for INR batches.');
                }

                $batch->update([
                    'status' => 'completed',
                    'processed_at' => now(),
                    'hold_status' => 'none',
                    'hold_amount' => '0.000000',
                    'released_amount' => $batch->total_amount,
                ]);

                Log::info('Bank settlement recorded', [
                    'batch_id' => $batchId,
                    'merchant_id' => $batch->merchant_id,
                    'currency' => $batch->currency,
                    'admin_id' => $admin->id,
                    'reason' => $request->reason,
                    'bank_reference' => $request->bank_reference ?? null,
                    'bank_reference_type' => $request->bank_reference_type ?? null,
                ]);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'NOT_FOUND', 'message' => 'Settlement batch not found or not pending'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('bank_settlement_recorded', [
            'entity_type' => 'credit_batch',
            'new_values' => [
                'batch_id' => $batchId,
                'reason' => $request->reason,
                'bank_reference' => $request->bank_reference ?? null,
                'bank_reference_type' => $request->bank_reference_type ?? null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Bank settlement recorded. No payout wallet entry was created.',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // MANUAL RELEASE — Admin manually settles a pending manual batch
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /admin/settlements/{batchId}/manual-release
     *
     * Used for merchants whose settlement timing is set to `manual`.
     * The admin explicitly approves the batch and triggers settlement
     * into the payout wallet immediately.
     */
    public function manualReleaseSettlement(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'reason' => ['sometimes', 'string', 'max:500'],
            // Optional: the admin can indicate a destination payout wallet placeholder id
            'payout_wallet_id' => ['sometimes', 'string', 'max:255'],
        ]);

        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($batchId, $admin, $request) {
                $batch = CreditBatch::where('uuid', $batchId)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($batch->timing_type !== 'manual') {
                    abort(422, 'This batch is not configured for manual settlement release.');
                }

                // Optionally record the intended payout wallet in logs for audit. No DB schema change.
                $releaseContext = [
                    'admin_id' => $admin->id,
                    'payout_wallet_id' => $request->payout_wallet_id ?? null,
                    'reason' => $request->reason ?? null,
                ];

                // Persist release_context on the batch so downstream processing can observe it
                $persistContext = [
                    'released_by'     => $admin->id,
                    'payout_wallet_id' => $request->payout_wallet_id ?? null,
                    'reason'          => $request->reason ?? null,
                    'released_at'     => now()->toIso8601String(),
                ];

                $batch->update([
                    'batch_window' => now(),
                    'release_context' => $persistContext,
                ]);

                // Process the batch (actual crediting to merchant settlement wallet)
                $this->creditQueueService->processBatch($batch);

                Log::info('Manual settlement release executed', array_merge([ 
                    'batch_id' => $batchId,
                    'merchant_id' => $batch->merchant_id,
                    'currency' => $batch->currency,
                ], $persistContext));
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'NOT_FOUND', 'message' => 'Settlement batch not found or not pending'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('manual_settlement_released', [
            'entity_type' => 'credit_batch',
            'new_values' => [
                'batch_id' => $batchId,
                'reason' => $request->reason ?? 'Manual admin release',
                'payout_wallet_id' => $request->payout_wallet_id ?? null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Manual settlement batch released into the payout wallet',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // RELEASE — Release held amount into next settlement
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /admin/settlements/{batchId}/release
     *
     * Releases held amount — it will be credited in the NEXT settlement.
     * Creates a new CreditQueue entry with next batch window.
     * Does NOT affect current batch timing for other items.
     *
     * Request:
     * { "reason": "Hold cleared after review" }
     */
    public function releaseHold(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($request, $batchId, $admin) {

                $batch = CreditBatch::where('uuid', $batchId)
                    ->whereIn('hold_status', ['partial_hold', 'full_hold'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $precision     = MerchantSettlementWallet::getDecimals($batch->currency);
                $holdAmountStr = MoneyService::formatToDecimals($batch->held_amount ?? '0', $precision);

                if (MoneyService::compare($holdAmountStr, '0', $precision) <= 0) {
                    abort(422, 'No held amount to release on this batch');
                }

                // Calculate next batch window for this merchant
                $nextWindow = $this->settlementTimingService->calculateBatchWindow(
                    $batch->merchant_id,
                    $batch->currency,
                    now()
                );

                // Create or find next batch
                $nextBatch = CreditBatch::firstOrCreate(
                    [
                        'merchant_id'  => $batch->merchant_id,
                        'currency'     => $batch->currency,
                        'batch_window' => $nextWindow,
                    ],
                    [
                        'uuid'         => Str::uuid(),
                        'timing_type'  => $batch->timing_type,
                        'status'       => 'pending',
                        'total_amount' => '0',
                    ]
                );

                // Add held amount to next batch total
                DB::statement(
                    'UPDATE credit_batches
                     SET total_amount = total_amount + ?,
                         payment_count = payment_count + 1
                     WHERE id = ?',
                    [$holdAmountStr, $nextBatch->id]
                );

                // Create a new CreditQueue entry for the released amount
                // payment_order_id = 0 (admin-initiated release, no specific order)
                // Using a special admin-release entry

                $placeholderOrderId = $this->getPlaceholderPaymentOrderId($batch->merchant_id);
                if (!$placeholderOrderId) {
                    abort(422, 'Cannot release hold: no payment orders found for this merchant.');
                }
                CreditQueue::create([
                    'uuid'                 => Str::uuid(),
                    'merchant_id'          => $batch->merchant_id,
                    'payment_order_id'     => $placeholderOrderId,
                    'currency'             => $batch->currency,
                    'amount'               => $holdAmountStr,
                    'payment_confirmed_at' => now(),
                    'credit_after'         => $nextWindow,
                    'batch_window'         => $nextWindow,
                    'timing_type'          => $batch->timing_type,
                    'timing_config'        => ['source' => 'admin_hold_release', 'original_batch' => $batchId],
                    'status'               => 'waiting',
                ]);

                // Re-activate queue items that were on_hold (for full hold)
                if ($batch->hold_status === 'full_hold') {
                    // Move on_hold items to the next batch
                    CreditQueue::where('merchant_id', $batch->merchant_id)
                        ->where('currency', $batch->currency)
                        ->where('batch_window', $batch->batch_window)
                        ->where('status', 'on_hold')
                        ->update([
                            'status'       => 'waiting',
                            'batch_window' => $nextWindow,
                            'credit_after' => $nextWindow,
                            'hold_reason'  => null,
                            'held_by'      => null,
                        ]);

                    // Update old batch
                    DB::statement(
                        'UPDATE credit_batches SET total_amount = 0, payment_count = 0 WHERE id = ?',
                        [$batch->id]
                    );
                }

                // Update current batch hold status
                $batch->update([
                    'released_amount' => $holdAmountStr,
                    'held_amount'     => '0.000000',
                    'hold_status'     => 'released',
                    'hold_reason'     => $batch->hold_reason . ' | Released: ' . $request->reason,
                ]);

                Log::info("Settlement hold released", [
                    'batch_id'      => $batchId,
                    'hold_amount'   => $holdAmountStr,
                    'next_batch_id' => $nextBatch->uuid,
                    'admin_id'      => $admin->id,
                ]);
            });

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'No held settlement batch found with this ID'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'CONFLICT', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('settlement_hold_released', [
            'entity_type' => 'credit_batch',
            'new_values'  => [
                'batch_id' => $batchId,
                'reason'   => $request->reason,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Held settlement amount released and queued for next settlement window',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // MOVE TO TREASURY — Move held amount to treasury
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /admin/settlements/{batchId}/to-treasury
     *
     * Moves held USDT to treasury (not returned to merchant).
     * Use case: fraud, dispute resolution, compliance seizure.
     *
     * This is a VIRTUAL move — the USDT is already in the main wallet.
     * We update:
     *   - merchant settlement wallet: usdt_pending -= held_amount
     *   - treasury wallet: cached_usdt_balance += held_amount
     *   - Ledger entries for both
     *   - Cancel the held credit queue items
     *
     * Requires SECOND 2FA confirmation (high-risk action).
     *
     * Request:
     * { "reason": "Fraud confirmed by compliance team", "two_fa_code": "123456" }
     */
    public function moveHeldToTreasury(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'reason'      => ['required', 'string', 'max:500'],
            'two_fa_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $admin = $request->attributes->get('admin');

        // ── Second 2FA verification ───────────────────────────
        $failKey = "admin_2fa_fails:{$admin->id}";
        $fails   = Cache::get($failKey, 0);

        if ($fails >= 5) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => '2FA_LOCKED', 'message' => 'Too many failed 2FA attempts'],
            ], 429);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        if (!$google2fa->verifyKey($admin->getTwoFaSecret(), $request->two_fa_code, 1)) {
            Cache::put($failKey, $fails + 1, now()->addMinutes(15));
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        Cache::forget($failKey);

        try {
            DB::transaction(function () use ($request, $batchId, $admin) {

                $batch = CreditBatch::where('uuid', $batchId)
                    ->whereIn('hold_status', ['partial_hold', 'full_hold'])
                    ->lockForUpdate()
                    ->firstOrFail();

                // Only USDT can move to treasury (INR/native coins need separate handling)
                if ($batch->currency !== 'USDT') {
                    abort(422, "Only USDT batches can be moved to treasury. This batch is {$batch->currency}.");
                }

                $precision     = 6; // USDT
                $holdAmountStr = MoneyService::formatToDecimals($batch->held_amount ?? '0', $precision);

                if (MoneyService::compare($holdAmountStr, '0', $precision) <= 0) {
                    abort(422, 'No held amount to move on this batch');
                }

                // ── 1. Deduct from merchant settlement wallet (pending) ─
                $wallet = MerchantSettlementWallet::where('merchant_id', $batch->merchant_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $pendingBefore = MoneyService::formatToDecimals($wallet->usdt_pending, $precision);
                $pendingAfter  = MoneyService::sub($pendingBefore, $holdAmountStr, $precision);

                // Guard: pending must cover the hold amount
                if (MoneyService::compare($pendingBefore, $holdAmountStr, $precision) < 0) {
                    Log::warning("Settlement to-treasury: pending balance lower than hold amount", [
                        'pending'     => $pendingBefore,
                        'hold_amount' => $holdAmountStr,
                        'batch_id'    => $batchId,
                    ]);
                    // Use whatever is available in pending
                    $holdAmountStr = $pendingBefore;
                    $pendingAfter  = '0.000000';
                }

                DB::statement(
                    'UPDATE merchant_settlement_wallets
                     SET usdt_pending = usdt_pending - ?
                     WHERE merchant_id = ?',
                    [$holdAmountStr, $batch->merchant_id]
                );

                // Ledger: debit from merchant settlement
                SettlementWalletLedger::create([
                    'merchant_id'    => $batch->merchant_id,
                    'currency'       => 'USDT',
                    'entry_type'     => 'debit_settlement_hold',
                    'amount'         => $holdAmountStr,
                    'balance_before' => $pendingBefore,
                    'balance_after'  => $pendingAfter,
                    'reference_type' => 'credit_batch',
                    'reference_id'   => $batch->id,
                    'reference_uuid' => $batch->uuid,
                    'description'    => "Settlement hold moved to treasury: {$request->reason}",
                    'created_by'     => 'admin:' . $admin->id,
                ]);

                // ── 2. Credit to treasury wallet ──────────────
                // Prefer TRC20 treasury (cheapest chain for future sweeps)
                $treasury = TreasuryWallet::where('is_active', true)
                    ->orderByRaw("FIELD(chain, 'TRC20', 'BEP20', 'ERC20')")
                    ->lockForUpdate()
                    ->firstOrFail();

                $treasuryBefore = MoneyService::formatToDecimals($treasury->cached_usdt_balance, $precision);
                $treasuryAfter  = MoneyService::add($treasuryBefore, $holdAmountStr, $precision);

                DB::statement(
                    'UPDATE treasury_wallets
                     SET cached_usdt_balance = cached_usdt_balance + ?,
                         balance_updated_at  = ?
                     WHERE id = ?',
                    [$holdAmountStr, now(), $treasury->id]
                );

                TreasuryLedger::create([
                    'treasury_wallet_id' => $treasury->id,
                    'chain'              => $treasury->chain,
                    'entry_type'         => 'credit_admin_topup',
                    'amount'             => $holdAmountStr,
                    'balance_before'     => $treasuryBefore,
                    'balance_after'      => $treasuryAfter,
                    'reference_type'     => 'admin',
                    'description'        => "Settlement hold from merchant #{$batch->merchant_id}: {$request->reason}",
                    'created_by'         => 'admin:' . $admin->id,
                ]);

                // ── 3. Cancel held credit queue items ─────────
                CreditQueue::where('merchant_id', $batch->merchant_id)
                    ->where('currency', $batch->currency)
                    ->where('batch_window', $batch->batch_window)
                    ->where('status', 'on_hold')
                    ->update(['status' => 'cancelled']);

                // ── 4. Update batch ───────────────────────────
                $batch->update([
                    'held_amount' => '0.000000',
                    'hold_status' => 'moved_to_treasury',
                    'hold_reason' => $batch->hold_reason . ' | Moved to treasury: ' . $request->reason,
                ]);

                Log::warning("Settlement hold moved to treasury", [
                    'batch_id'    => $batchId,
                    'merchant_id' => $batch->merchant_id,
                    'amount'      => $holdAmountStr,
                    'admin_id'    => $admin->id,
                    'reason'      => $request->reason,
                ]);
            });

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'No held settlement batch found with this ID'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('settlement_moved_to_treasury', [
            'entity_type' => 'credit_batch',
            'new_values'  => [
                'batch_id' => $batchId,
                'reason'   => $request->reason,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Held settlement amount successfully moved to treasury',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // PRIVATE HELPERS
    // ═══════════════════════════════════════════════════════════

    private function formatPayin(PaymentOrder $p): array
    {
        $decimals = $p->getTokenDecimals();

        return [
            'id'               => $p->uuid,

            // invoice fields
            'invoice_number'   => $p->invoice_number,
            'invoice_url'      => $p->invoice_number
                ? route('invoice.show', $p->invoice_number)
                : null,

            'merchant'         => [
                'id'           => $p->merchant->id,
                'name'         => $p->merchant->business_name,
                'email'        => $p->merchant->email,
                'account_type' => $p->merchant->account_type,
            ],
            'order_id'         => $p->merchant_order_id,
            'currency'         => $p->currency,
            'chain'            => $p->chain,
            'token_type'       => $p->token_type ?? 'stablecoin',
            'requested_amount' => MoneyService::formatToDecimals($p->requested_amount, $decimals),
            'gas_fee'          => MoneyService::formatToDecimals($p->gas_fee_usdt, 6),
            'platform_fee'     => MoneyService::formatToDecimals($p->platform_fee_amount, $decimals),
            'net_amount'       => MoneyService::formatToDecimals($p->net_merchant_amount, $decimals),
            'received_amount'  => $p->received_amount
                ? MoneyService::formatToDecimals($p->received_amount, $decimals)
                : null,
            'status'           => $p->status,
            'sweep_status'     => $p->sweep_status,
            'is_partial'       => $p->is_partial,
            'is_late_payment'  => $p->is_late_payment,
            'tx_hash'          => $p->payment_tx_hash,
            'deposit_address'  => $p->deposit_address,
            'confirmed_at'     => $p->payment_confirmed_at,
            'expires_at'       => $p->expires_at,
            'created_at'       => $p->created_at,
            'created_via'      => $p->created_via,
        ];
    }

    private function formatBatch(CreditBatch $b, bool $detailed = false): array
    {
        $precision = MerchantSettlementWallet::getDecimals($b->currency);

        $heldAmount = MoneyService::formatToDecimals($b->held_amount ?? '0', $precision);
        $totalAmount= MoneyService::formatToDecimals($b->total_amount, $precision);
        $netAmount  = MoneyService::sub($totalAmount, $heldAmount, $precision);
        $settlementMode = $this->normalizeSettlementMode($b->timing_type);

        $data = [
            'id'               => $b->uuid,
            'merchant'         => [
                'id'   => $b->merchant->id,
                'name' => $b->merchant->business_name,
            ],
            'currency'         => $b->currency,
            'timing_type'      => $b->timing_type,
            'settlement_mode'  => $settlementMode,
            'ui_contract'      => $this->buildBatchUiContract($b, $settlementMode),
            'payment_count'    => (int) $b->payment_count,
            'total_amount'     => $totalAmount,
            'held_amount'      => $heldAmount,
            'released_amount'  => MoneyService::formatToDecimals($b->released_amount ?? '0', $precision),
            'net_settlement'   => $netAmount,
            'batch_window'     => $b->batch_window,
            'is_upcoming'      => $b->batch_window > now(),
            'minutes_until'    => $b->batch_window > now()
                ? (int) now()->diffInMinutes($b->batch_window)
                : 0,
            'status'           => $b->status,
            'hold_status'      => $b->hold_status ?? 'none',
            'hold_reason'      => $b->hold_reason,
            'held_at'          => $b->held_at,
            'processed_at'     => $b->processed_at,
        ];

        if ($detailed) {
            $data['held_by_admin_id'] = $b->held_by;
        }

        return $data;
    }

    private function normalizeSettlementMode(?string $timingType): string
    {
        return match ($timingType) {
            'manual' => 'manual_release',
            'instant', 'hourly', 'daily', 'weekly' => 'auto_payout',
            default => 'auto_payout',
        };
    }

    private function buildBatchUiContract(CreditBatch $batch, string $settlementMode): array
    {
        $baseEndpoint = '/admin/settlements/' . $batch->uuid;

        $actions = [
            'bank_settlement' => [
                'type'      => 'bank_settlement',
                'route'     => route('admin.settlements.bank-settlement', ['batchId' => $batch->uuid]),
                'payload'   => [
                    'type'          => 'bank_settlement',
                    'reason'        => 'string',
                    'bank_reference'=> 'string',
                    'settlement_id' => $batch->uuid,
                ],
            ],
        ];

        if ($settlementMode === 'manual_release') {
            $actions['manual_release'] = [
                'type'    => 'manual_release',
                'route'   => route('admin.settlements.manual-release', ['batchId' => $batch->uuid]),
                'payload' => [
                    'type'               => 'manual_release',
                    'payout_wallet_id'   => 'string',
                    'reason'             => 'string',
                    'settlement_id'      => $batch->uuid,
                ],
            ];
        }

        return [
            'mode'               => $settlementMode,
            'base_route'         => $baseEndpoint,
            'payout_destination' => $settlementMode === 'manual_release'
                ? 'payout_wallet_placeholder'
                : 'payout_wallet_placeholder',
            'actions'            => $actions,
        ];
    }

    /**
     * For admin-released credit queue entries we need a payment_order_id.
     * Since credit_queue has FK on payment_order_id, we need a valid order.
     * Get the most recent completed order for this merchant as reference.
     * This is a reference-only field — the amount comes from the hold release.
     */
    private function getPlaceholderPaymentOrderId(int $merchantId): ?int
    {
        // Try completed orders first
        $order = PaymentOrder::where('merchant_id', $merchantId)
            ->whereIn('status', ['completed', 'confirmed', 'sweeping'])
            ->latest()
            ->value('id');

        if ($order) return $order;

        // Fallback: any order
        $order = PaymentOrder::where('merchant_id', $merchantId)
            ->latest()
            ->value('id');

        return $order; // May be null — handled by caller
    }
}