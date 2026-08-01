<?php
// app/Http/Controllers/Merchant/SettlementWalletController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantSettlementWallet;
use App\Models\SettlementWalletLedger;
use App\Models\CreditQueue;
use App\Models\CreditBatch;
use App\Models\Payout;
use App\Models\Conversion;
use App\Models\PaymentOrder;
use App\Models\MerchantWithdrawalAddress;
use App\Models\MerchantBankAccount;
use App\Services\RateService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SettlementWalletController extends Controller
{
    public function __construct(
        private RateService $rateService
    ) {}

    // ─── Main Wallet Overview ─────────────────────────────────

    /**
     * GET /merchant/settlement-wallet
     *
     * Returns everything the merchant needs to see
     * on their payout wallet screen:
     *  - Current balances (available/pending/locked)
     *  - Next pending credits with ETA
     *  - Withdrawal destinations configured
     *  - Whether they can withdraw each currency
     *  - Recent activity (last 10 entries)
     *  - Current exchange rate
     */
    public function index(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $wallet   = MerchantSettlementWallet::where('merchant_id', $merchant->id)
            ->firstOrFail();

        // Next pending credit ETA per currency
        $nextUsdt = CreditQueue::where('merchant_id', $merchant->id)
            ->where('currency', 'USDT')
            ->where('status', 'waiting')
            ->orderBy('batch_window')
            ->first();

        $nextInr = CreditQueue::where('merchant_id', $merchant->id)
            ->where('currency', 'INR')
            ->where('status', 'waiting')
            ->orderBy('batch_window')
            ->first();

        // Withdrawal readiness
        $canWithdrawUsdt = $this->canWithdrawUsdt($merchant, $wallet);
        $canWithdrawInr  = $this->canWithdrawInr($merchant, $wallet);

        // Active payouts (in flight)
        $activePayouts = Payout::where('merchant_id', $merchant->id)
            ->whereIn('status', ['pending', 'approved', 'processing', 'in_transit'])
            ->get(['uuid', 'currency', 'gross_amount', 'status', 'created_at']);

        // Recent ledger entries
        $recentActivity = SettlementWalletLedger::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        // Current rate
        $rate = null;
        try {
            $rateModel = $this->rateService->getCurrentRate();
            $rate = [
                'mid_rate'  => \App\Services\MoneyService::formatToDecimals($rateModel->mid_rate ?? '0', 6),
                'buy_rate'  => \App\Services\MoneyService::formatToDecimals($rateModel->buy_rate ?? '0', 6),
                'sell_rate' => \App\Services\MoneyService::formatToDecimals($rateModel->sell_rate ?? '0', 6),
                'updated'   => $rateModel->valid_from,
            ];
        } catch (\Exception $e) {
            // Rate unavailable — show null
        }

        return response()->json([
            'success' => true,
            'data'    => [

                // ── Balances ─────────────────────────────────
                'balances' => [
                    'usdt' => [
                            'available'     => \App\Services\MoneyService::formatToDecimals($wallet->usdt_available ?? '0', 6),
                            'pending'       => \App\Services\MoneyService::formatToDecimals($wallet->usdt_pending ?? '0', 6),
                            'locked'        => \App\Services\MoneyService::formatToDecimals($wallet->usdt_locked ?? '0', 6),
                            'total'         => \App\Services\MoneyService::formatToDecimals(\App\Services\MoneyService::add(\App\Services\MoneyService::add($wallet->usdt_available ?? '0', $wallet->usdt_pending ?? '0', 6), $wallet->usdt_locked ?? '0', 6), 6),
                            'next_credit'   => $nextUsdt ? [
                                'amount'      => \App\Services\MoneyService::formatToDecimals($nextUsdt->amount ?? '0', 6),
                                'arrives_at'  => $nextUsdt->batch_window,
                                'minutes_left'=> max(0, now()->diffInMinutes($nextUsdt->batch_window, false)),
                            ] : null,
                        ],
                    'inr' => [
                        'available'   => \App\Services\MoneyService::formatToDecimals($wallet->inr_available ?? '0', 2),
                        'pending'     => \App\Services\MoneyService::formatToDecimals($wallet->inr_pending ?? '0', 2),
                        'locked'      => \App\Services\MoneyService::formatToDecimals($wallet->inr_locked ?? '0', 2),
                        'total'       => \App\Services\MoneyService::formatToDecimals(\App\Services\MoneyService::add(\App\Services\MoneyService::add($wallet->inr_available ?? '0', $wallet->inr_pending ?? '0', 2), $wallet->inr_locked ?? '0', 2), 2),
                        'next_credit' => $nextInr ? [
                            'amount'      => \App\Services\MoneyService::formatToDecimals($nextInr->amount ?? '0', 2),
                            'arrives_at'  => $nextInr->batch_window,
                            'minutes_left'=> max(0, now()->diffInMinutes($nextInr->batch_window, false)),
                        ] : null,
                    ],
                ],

                // ── Withdrawal Readiness ──────────────────────
                'withdrawal_status' => [
                    'usdt' => $canWithdrawUsdt,
                    'inr'  => $canWithdrawInr,
                ],

                // ── Active Payouts (in flight) ────────────────
                'active_payouts' => $activePayouts->map(fn($p) => [
                    'id'         => $p->uuid,
                    'currency'   => $p->currency,
                    'amount'     => \App\Services\MoneyService::formatToDecimals($p->gross_amount ?? '0', $p->currency === 'USDT' ? 6 : 2),
                    'status'     => $p->status,
                    'created_at' => $p->created_at,
                ]),

                // ── Recent Activity ───────────────────────────
                'recent_activity' => $recentActivity->map(
                    fn($l) => $this->formatLedgerEntry($l)
                ),

                // ── Exchange Rate ─────────────────────────────
                'exchange_rate' => $rate,
            ],
        ]);
    }

    // ─── Ledger (Full History) ────────────────────────────────

    /**
     * GET /merchant/settlement-wallet/ledger
     *
     * Full paginated transaction history.
     * Every credit, debit, fee, conversion shown here.
     *
     * Query params:
     *   currency: USDT or INR
     *   type: credit or debit
     *   from_date, to_date
     *   per_page
     */
    public function ledger(Request $request): JsonResponse
    {
        $request->validate([
            'currency'  => ['sometimes', 'in:USDT,INR'],
            'type'      => ['sometimes', 'in:credit,debit'],
            'from_date' => ['sometimes', 'date'],
            'to_date'   => ['sometimes', 'date'],
            'per_page'  => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $merchant = $request->attributes->get('merchant');

        $query = SettlementWalletLedger::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at');

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper($request->currency));
        }

        if ($request->filled('type')) {
            if ($request->type === 'credit') {
                $query->where('entry_type', 'like', 'credit_%');
            } else {
                $query->where('entry_type', 'like', 'debit_%');
            }
        }

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        $ledger = $query->paginate($request->input('per_page', 20));

        // Running totals for the filtered period
        $creditTotal = SettlementWalletLedger::where('merchant_id', $merchant->id)
            ->when($request->filled('currency'), fn($q) => $q->where('currency', strtoupper($request->currency)))
            ->when($request->filled('from_date'), fn($q) => $q->whereDate('created_at', '>=', $request->from_date))
            ->when($request->filled('to_date'),   fn($q) => $q->whereDate('created_at', '<=', $request->to_date))
            ->where('entry_type', 'like', 'credit_%')
            ->selectRaw('currency, SUM(amount) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency');

        $debitTotal = SettlementWalletLedger::where('merchant_id', $merchant->id)
            ->when($request->filled('currency'), fn($q) => $q->where('currency', strtoupper($request->currency)))
            ->when($request->filled('from_date'), fn($q) => $q->whereDate('created_at', '>=', $request->from_date))
            ->when($request->filled('to_date'),   fn($q) => $q->whereDate('created_at', '<=', $request->to_date))
            ->where('entry_type', 'like', 'debit_%')
            ->selectRaw('currency, SUM(amount) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency');

        return response()->json([
            'success' => true,
            'data'    => [
                'entries'    => $ledger->map(fn($l) => $this->formatLedgerEntry($l, true)),
                'pagination' => [
                    'total'        => $ledger->total(),
                    'per_page'     => $ledger->perPage(),
                    'current_page' => $ledger->currentPage(),
                    'last_page'    => $ledger->lastPage(),
                ],
                'period_totals' => [
                    'credits' => [
                        'USDT' => \App\Services\MoneyService::formatToDecimals($creditTotal['USDT'] ?? '0', 6),
                        'INR'  => \App\Services\MoneyService::formatToDecimals($creditTotal['INR'] ?? '0', 2),
                    ],
                    'debits' => [
                        'USDT' => \App\Services\MoneyService::formatToDecimals($debitTotal['USDT'] ?? '0', 6),
                        'INR'  => \App\Services\MoneyService::formatToDecimals($debitTotal['INR'] ?? '0', 2),
                    ],
                ],
            ],
        ]);
    }

    // ─── Pending Credits ──────────────────────────────────────

    /**
     * GET /merchant/settlement-wallet/pending-credits
     *
     * Shows all upcoming credits with:
     * - How much arrives
     * - When it arrives (batch_window)
     * - Countdown in minutes
     * - Which payments are in each batch
     */
    public function pendingCredits(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        // Get all pending batches
        $batches = CreditBatch::where('merchant_id', $merchant->id)
            ->where('status', 'pending')
            ->orderBy('batch_window')
            ->get();

        // For each batch, get the individual queue items
        $result = $batches->map(function ($batch) {
            $items = CreditQueue::where('merchant_id', $batch->merchant_id)
                ->where('currency', $batch->currency)
                ->where('batch_window', $batch->batch_window)
                ->where('status', 'waiting')
                ->with('paymentOrder:id,uuid,merchant_order_id,requested_amount,chain')
                ->get();

            $minutesLeft = max(0, now()->diffInMinutes($batch->batch_window, false));
            $hoursLeft   = floor($minutesLeft / 60);
            $minsLeft    = $minutesLeft % 60;

            $timeLabel = $minutesLeft <= 0
                ? 'Processing now...'
                : ($hoursLeft > 0
                    ? "{$hoursLeft}h {$minsLeft}m"
                    : "{$minsLeft}m");

            return [
                'batch_id'      => $batch->uuid,
                'currency'      => $batch->currency,
                'total_amount'  => \App\Services\MoneyService::formatToDecimals($batch->total_amount ?? '0', $batch->currency === 'USDT' ? 6 : 2),
                'payment_count' => (int) $batch->payment_count,
                'arrives_at'    => $batch->batch_window,
                'minutes_left'  => $minutesLeft,
                'time_label'    => $timeLabel,
                'timing_type'   => $batch->timing_type,
                'payments'      => $items->map(fn($item) => [
                    'payment_id'  => $item->paymentOrder?->uuid,
                    'order_id'    => $item->paymentOrder?->merchant_order_id,
                'amount'      => \App\Services\MoneyService::formatToDecimals($item->amount ?? '0', $item->currency === 'USDT' ? 6 : 2),
                    'chain'       => $item->paymentOrder?->chain,
                    'confirmed_at'=> $item->payment_confirmed_at,
                ]),
            ];
        });

        // Group by currency
        $grouped = $result->groupBy('currency');

        // Total pending per currency
        $totalPendingUsdt = $result->where('currency', 'USDT')->sum('total_amount');
        $totalPendingInr  = $result->where('currency', 'INR')->sum('total_amount');

        return response()->json([
            'success' => true,
            'data'    => [
                'pending_batches'   => $grouped,
                'total_pending'     => [
                                    'USDT' => \App\Services\MoneyService::formatToDecimals($totalPendingUsdt ?? '0', 6),
                                    'INR'  => \App\Services\MoneyService::formatToDecimals($totalPendingInr ?? '0', 2),
                ],
                'batch_count'       => $batches->count(),
            ],
        ]);
    }

    // ─── Lifetime Summary ─────────────────────────────────────

    /**
     * GET /merchant/settlement-wallet/summary
     *
     * Lifetime statistics:
     * - Total received
     * - Total withdrawn
     * - Total fees paid
     * - Total converted
     * - Payout history breakdown
     */
    public function summary(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)
            ->firstOrFail();

        // Payout stats
        $payoutStats = Payout::where('merchant_id', $merchant->id)
            ->where('status', 'completed')
            ->selectRaw('
                currency,
                COUNT(*) as count,
                SUM(gross_amount) as total_gross,
                SUM(gas_fee) as total_gas,
                SUM(net_amount) as total_net
            ')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        // Conversion stats
        $conversionStats = Conversion::where('merchant_id', $merchant->id)
            ->where('status', 'completed')
            ->selectRaw('
                from_currency,
                to_currency,
                COUNT(*) as count,
                SUM(from_amount) as total_from,
                SUM(to_amount) as total_to,
                SUM(fee_amount) as total_fees
            ')
            ->groupBy('from_currency', 'to_currency')
            ->get();

        // Payment stats (what was received via gateway)
        $paymentStats = PaymentOrder::where('merchant_id', $merchant->id)
            ->whereIn('status', ['confirmed', 'completed'])
            ->selectRaw('
                currency,
                COUNT(*) as count,
                SUM(requested_amount) as total_received,
                SUM(platform_fee_amount) as total_fees,
                SUM(gas_fee_usdt) as total_gas
            ')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        return response()->json([
            'success' => true,
            'data'    => [

                // ── Current Balances ──────────────────────────
                'current_balances' => [
                    'usdt' => [
                        'available' => \App\Services\MoneyService::formatToDecimals($wallet->usdt_available ?? '0', 6),
                        'pending'   => \App\Services\MoneyService::formatToDecimals($wallet->usdt_pending ?? '0', 6),
                        'locked'    => \App\Services\MoneyService::formatToDecimals($wallet->usdt_locked ?? '0', 6),
                    ],
                    'inr' => [
                        'available' => \App\Services\MoneyService::formatToDecimals($wallet->inr_available ?? '0', 2),
                        'pending'   => \App\Services\MoneyService::formatToDecimals($wallet->inr_pending ?? '0', 2),
                        'locked'    => \App\Services\MoneyService::formatToDecimals($wallet->inr_locked ?? '0', 2),
                    ],
                ],

                // ── Lifetime Received ─────────────────────────
                'lifetime_received' => [
                    'usdt' => [
                        'total'       => \App\Services\MoneyService::formatToDecimals($wallet->usdt_total_received ?? '0', 6),
                        'payment_count'=> (int) ($paymentStats->get('USDT')?->count ?? 0),
                        'fees_paid'   => \App\Services\MoneyService::formatToDecimals($wallet->usdt_total_fees_paid ?? '0', 6),
                    ],
                    'inr' => [
                        'total'        => \App\Services\MoneyService::formatToDecimals($wallet->inr_total_received ?? '0', 2),
                        'payment_count'=> (int) ($paymentStats->get('INR')?->count ?? 0),
                        'fees_paid'    => \App\Services\MoneyService::formatToDecimals($wallet->inr_total_fees_paid ?? '0', 2),
                    ],
                ],

                // ── Lifetime Withdrawn ────────────────────────
                'lifetime_withdrawn' => [
                    'usdt' => [
                        'total'       => \App\Services\MoneyService::formatToDecimals($wallet->usdt_total_withdrawn ?? '0', 6),
                        'count'       => (int) ($payoutStats->get('USDT')?->count ?? 0),
                        'total_gas'   => \App\Services\MoneyService::formatToDecimals($payoutStats->get('USDT')?->total_gas ?? '0', 6),
                        'total_net'   => \App\Services\MoneyService::formatToDecimals($payoutStats->get('USDT')?->total_net ?? '0', 6),
                    ],
                    'inr' => [
                        'total'       => \App\Services\MoneyService::formatToDecimals($wallet->inr_total_withdrawn ?? '0', 2),
                        'count'       => (int) ($payoutStats->get('INR')?->count ?? 0),
                        'total_net'   => \App\Services\MoneyService::formatToDecimals($payoutStats->get('INR')?->total_net ?? '0', 2),
                    ],
                ],

                // ── Lifetime Conversions ──────────────────────
                'lifetime_conversions' => $conversionStats->map(fn($c) => [
                    'direction'   => "{$c->from_currency}→{$c->to_currency}",
                    'count'       => (int) $c->count,
                    'total_from'  => \App\Services\MoneyService::formatToDecimals($c->total_from ?? '0', $c->from_currency === 'USDT' ? 6 : 2),
                    'total_to'    => \App\Services\MoneyService::formatToDecimals($c->total_to ?? '0', $c->to_currency === 'USDT' ? 6 : 2),
                    'total_fees'  => \App\Services\MoneyService::formatToDecimals($c->total_fees ?? '0', $c->from_currency === 'USDT' ? 6 : 2),
                ])->values(),

                // ── Lifetime Converted (from wallet table) ────
                'lifetime_converted' => [
                    'usdt_converted' => \App\Services\MoneyService::formatToDecimals($wallet->usdt_total_converted ?? '0', 6),
                    'inr_converted'  => \App\Services\MoneyService::formatToDecimals($wallet->inr_total_converted ?? '0', 2),
                ],
            ],
        ]);
    }

    // ─── Withdrawal Readiness Check ───────────────────────────

    /**
     * Check if merchant can withdraw USDT right now.
     * Returns status + reason if blocked.
     */
    private function canWithdrawUsdt(
        $merchant,
        MerchantSettlementWallet $wallet
    ): array {
        $available = $wallet->usdt_available ?? '0';
        $minAmount = $merchant->payoutSettings?->min_withdrawal_usdt ?? '10';

        // Compare using MoneyService to avoid float conversions
        if (\App\Services\MoneyService::compare($available, '0', 6) <= 0) {
            return [
                'can_withdraw'   => false,
                'available'      => \App\Services\MoneyService::formatToDecimals($available, 6),
                'min_amount'     => \App\Services\MoneyService::formatToDecimals($minAmount, 6),
                'reason'         => 'No USDT balance available',
                'reason_code'    => 'NO_BALANCE',
                'addresses'      => [],
            ];
        }

        if (\App\Services\MoneyService::compare($available, $minAmount, 6) < 0) {
            return [
                'can_withdraw'   => false,
                'available'      => \App\Services\MoneyService::formatToDecimals($available, 6),
                'min_amount'     => \App\Services\MoneyService::formatToDecimals($minAmount, 6),
                'reason'         => "Minimum withdrawal is " . \App\Services\MoneyService::formatToDecimals($minAmount, 6) . " USDT",
                'reason_code'    => 'BELOW_MINIMUM',
                'addresses'      => [],
            ];
        }

        // Check verified withdrawal addresses
        $addresses = \App\Models\MerchantWithdrawalAddress::where('merchant_id', $merchant->id)
            ->where('is_verified', true)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'chain', 'address', 'label', 'available_after', 'is_primary']);

        $availableAddresses = $addresses->filter(fn($a) => $a->isAvailable());

        if ($addresses->isEmpty()) {
            return [
                'can_withdraw'   => false,
                'available'      => $available,
                'min_amount'     => $minAmount,
                'reason'         => 'No withdrawal address added. Please add and verify a crypto wallet address.',
                'reason_code'    => 'NO_ADDRESS',
                'addresses'      => [],
            ];
        }

        if ($availableAddresses->isEmpty()) {
            // Addresses exist but all in cooling
            $nextAvailable = $addresses->sortBy('available_after')->first();
            $hoursLeft     = $nextAvailable?->coolingHoursRemaining() ?? 24;

            return [
                'can_withdraw'   => false,
                'available'      => $available,
                'min_amount'     => $minAmount,
                'reason'         => "Address cooling period active. Available in {$hoursLeft} hours.",
                'reason_code'    => 'ADDRESS_COOLING',
                'addresses'      => $addresses->map(fn($a) => [
                    'id'              => $a->id,
                    'chain'           => $a->chain,
                    'address'         => $a->address,
                    'label'           => $a->label,
                    'is_primary'      => $a->is_primary,
                    'is_available'    => false,
                    'cooling_hours'   => $a->coolingHoursRemaining(),
                    'available_after' => $a->available_after,
                ]),
            ];
        }

        if (!$merchant->hasTwoFactor()) {
            return [
                'can_withdraw'   => false,
                'available'      => $available,
                'min_amount'     => $minAmount,
                'reason'         => 'Please enable 2FA to make withdrawals.',
                'reason_code'    => '2FA_NOT_ENABLED',
                'addresses'      => $availableAddresses->values(),
            ];
        }

        return [
            'can_withdraw'   => true,
            'available'      => $available,
            'min_amount'     => $minAmount,
            'max_amount'     => (float) ($merchant->payoutSettings?->max_withdrawal_usdt ?? 50000),
            'daily_limit'    => (float) ($merchant->payoutSettings?->daily_limit_usdt ?? 100000),
            'reason'         => null,
            'reason_code'    => null,
            'addresses'      => $availableAddresses->map(fn($a) => [
                'id'         => $a->id,
                'chain'      => $a->chain,
                'address'    => $a->address,
                'label'      => $a->label,
                'is_primary' => $a->is_primary,
                'is_available'=> true,
                'cooling_hours'=> 0,
            ])->values(),
        ];
    }

    /**
     * Check if merchant can withdraw INR right now.
     * Both merchant types can withdraw INR (after conversion or payment).
     */
    private function canWithdrawInr(
        $merchant,
        MerchantSettlementWallet $wallet
    ): array {
        $available = $wallet->inr_available ?? '0';
        $minAmount = $merchant->payoutSettings?->min_withdrawal_inr ?? '500';

        if (\App\Services\MoneyService::compare($available, '0', 2) <= 0) {
            return [
                'can_withdraw'  => false,
                'available'     => \App\Services\MoneyService::formatToDecimals($available, 2),
                'min_amount'    => \App\Services\MoneyService::formatToDecimals($minAmount, 2),
                'reason'        => 'No INR balance available',
                'reason_code'   => 'NO_BALANCE',
                'bank_accounts' => [],
            ];
        }

        if (\App\Services\MoneyService::compare($available, $minAmount, 2) < 0) {
            return [
                'can_withdraw'  => false,
                'available'     => \App\Services\MoneyService::formatToDecimals($available, 2),
                'min_amount'    => \App\Services\MoneyService::formatToDecimals($minAmount, 2),
                'reason'        => "Minimum withdrawal is ₹" . \App\Services\MoneyService::formatToDecimals($minAmount, 2),
                'reason_code'   => 'BELOW_MINIMUM',
                'bank_accounts' => [],
            ];
        }

        // Check verified bank accounts
        $bankAccounts = \App\Models\MerchantBankAccount::where('merchant_id', $merchant->id)
            ->where('is_verified', true)
            ->where('is_active', true)
            ->get(['id', 'bank_name', 'account_number_masked',
                   'account_holder_name', 'ifsc_code', 'is_primary']);

        if ($bankAccounts->isEmpty()) {
            return [
                'can_withdraw'  => false,
                'available'     => $available,
                'min_amount'    => $minAmount,
                'reason'        => 'No verified bank account. Please add and verify a bank account.',
                'reason_code'   => 'NO_BANK_ACCOUNT',
                'bank_accounts' => [],
            ];
        }

        if (!$merchant->hasTwoFactor()) {
            return [
                'can_withdraw'  => false,
                'available'     => $available,
                'min_amount'    => $minAmount,
                'reason'        => 'Please enable 2FA to make withdrawals.',
                'reason_code'   => '2FA_NOT_ENABLED',
                'bank_accounts' => $bankAccounts->values(),
            ];
        }

        return [
            'can_withdraw'  => true,
            'available'     => $available,
            'min_amount'    => $minAmount,
            'max_amount'    => (float) ($merchant->payoutSettings?->max_withdrawal_inr ?? 1000000),
            'daily_limit'   => (float) ($merchant->payoutSettings?->daily_limit_inr ?? 2000000),
            'reason'        => null,
            'reason_code'   => null,
            'bank_accounts' => $bankAccounts->map(fn($b) => [
                'id'              => $b->id,
                'bank_name'       => $b->bank_name,
                'account_masked'  => $b->account_number_masked,
                'holder_name'     => $b->account_holder_name,
                'ifsc'            => $b->ifsc_code,
                'is_primary'      => $b->is_primary,
            ])->values(),
        ];
    }

    // ─── Format Ledger Entry ──────────────────────────────────

    private function formatLedgerEntry(
        SettlementWalletLedger $ledger,
        bool $detailed = false
    ): array {
        // Human-readable label for each entry type
        $labels = [
            'credit_payment'          => 'Payment Received',
            'credit_conversion_in'    => 'Conversion Received',
            'credit_payout_reversal'  => 'Withdrawal Reversed',
            'credit_admin_adjustment' => 'Admin Credit',
            'debit_platform_fee'      => 'Platform Fee',
            'debit_gas_fee'           => 'Network Fee',
            'debit_conversion_out'    => 'Conversion Sent',
            'debit_conversion_fee'    => 'Conversion Fee',
            'debit_payout_lock'       => 'Withdrawal (Locked)',
            'debit_payout_complete'   => 'Withdrawal Sent',
            'debit_admin_adjustment'  => 'Admin Debit',
        ];

        // Icon/type for frontend
        $isCredit = str_starts_with($ledger->entry_type, 'credit');

        $data = [
            'id'             => $ledger->id,
            'type'           => $isCredit ? 'credit' : 'debit',
            'entry_type'     => $ledger->entry_type,
            'label'          => $labels[$ledger->entry_type] ?? $ledger->entry_type,
            'currency'       => $ledger->currency,
            'amount'         => \App\Services\MoneyService::formatToDecimals($ledger->amount ?? '0', $ledger->currency === 'USDT' ? 6 : 2),
            'balance_before' => \App\Services\MoneyService::formatToDecimals($ledger->balance_before ?? '0', $ledger->currency === 'USDT' ? 6 : 2),
            'balance_after'  => \App\Services\MoneyService::formatToDecimals($ledger->balance_after ?? '0', $ledger->currency === 'USDT' ? 6 : 2),
            'description'    => $ledger->description,
            'created_at'     => $ledger->created_at,
        ];

        if ($detailed) {
            $data['reference_type'] = $ledger->reference_type;
            $data['reference_id']   = $ledger->reference_id;
        }

        return $data;
    }
}