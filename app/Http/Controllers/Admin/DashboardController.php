<?php
// app/Http/Controllers/Admin/DashboardController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\PaymentOrder;
use App\Models\Payout;
use App\Models\MainWallet;
use App\Models\TreasuryWallet;
use App\Models\GasWallet;
use App\Models\InrPool;
use App\Models\MerchantKyc;
use App\Models\PlatformProfitTracker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\AdminAuditLog;

class DashboardController extends Controller
{
    // ─── Admin Dashboard ──────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'overview'         => $this->getOverview(),
                'wallet_balances'  => $this->getWalletBalances(),
                'pending_actions'  => $this->getPendingActions(),
                'today_volume'     => $this->getTodayVolume(),
                'recent_activity'  => $this->getRecentActivity(),
            ],
        ]);
    }

    // ─── Platform Overview ────────────────────────────────────

    private function getOverview(): array
    {
        return [
            'merchants' => [
                'total'          => Merchant::count(),
                'active'         => Merchant::where('status', 'active')->count(),
                'inr'            => Merchant::where('account_type', 'inr')->count(),
                'usdt'           => Merchant::where('account_type', 'usdt')->count(),
                'new_today'      => Merchant::whereDate('created_at', today())->count(),
            ],
            'payments'  => [
                'total'          => PaymentOrder::count(),
                'today'          => PaymentOrder::whereDate('created_at', today())->count(),
                'pending'        => PaymentOrder::whereIn('status', ['awaiting_payment', 'detecting', 'confirming'])->count(),
            ],
        ];
    }

    // ─── Wallet Balances ──────────────────────────────────────

    private function getWalletBalances(): array
    {
        $mainWallets = MainWallet::where('status', 'active')
            ->get()
            ->groupBy('chain')
            ->map(fn($wallets, $chain) => [
                'count'         => $wallets->count(),
                'total_usdt'    => \App\Services\MoneyService::formatToDecimals($wallets->sum('cached_usdt_balance'), 6),
                'wallets'       => $wallets->map(fn($w) => [
                    'label'   => $w->label,
                    'balance' => \App\Services\MoneyService::formatToDecimals($w->cached_usdt_balance, 6),
                    'status'  => $w->status,
                ]),
            ]);

        $treasury = TreasuryWallet::all()->map(fn($w) => [
            'chain'   => $w->chain,
            'balance' => \App\Services\MoneyService::formatToDecimals($w->cached_usdt_balance, 6),
            'is_low'  => $w->isBalanceLow(),
        ]);

        $gas = GasWallet::all()->map(fn($w) => [
            'chain'   => $w->chain,
            'token'   => $w->native_token,
            'balance' => \App\Services\MoneyService::formatToDecimals($w->cached_native_balance, 8),
            'is_low'  => $w->isBalanceLow(),
        ]);

        $inrPool = InrPool::first();

        return [
            'main_wallets'  => $mainWallets,
            'treasury'      => $treasury,
            'gas_wallets'   => $gas,
            'inr_pool'      => [
                'available' => \App\Services\MoneyService::formatToDecimals($inrPool->available_balance ?? '0', 2),
                'reserved'  => \App\Services\MoneyService::formatToDecimals($inrPool->reserved_balance ?? '0', 2),
                'is_low'    => $inrPool?->isLow() ?? false,
            ],
        ];
    }

    // ─── Pending Actions ──────────────────────────────────────

    private function getPendingActions(): array
    {
        return [
            'kyc_reviews'       => MerchantKyc::where('status', 'submitted')->count(),
            'payout_approvals'  => Payout::where('status', 'pending')
                ->where('requires_approval', true)->count(),
            'late_payments'     => PaymentOrder::where('status', 'late_payment')
                ->whereNull('late_payment_action')->count(),
            'partial_payments'  => PaymentOrder::where('status', 'partial')
                ->where('partial_action', 'pending_decision')->count(),
        ];
    }

    // ─── Today Volume ─────────────────────────────────────────

    private function getTodayVolume(): array
    {
        $usdt = PaymentOrder::where('currency', 'USDT')
            ->whereDate('created_at', today())
            ->whereIn('status', ['confirmed', 'completed'])
            ->selectRaw('COUNT(*) as count, SUM(requested_amount) as volume')
            ->first();

        $inr = PaymentOrder::where('currency', 'INR')
            ->whereDate('created_at', today())
            ->whereIn('status', ['confirmed', 'completed'])
            ->selectRaw('COUNT(*) as count, SUM(requested_amount) as volume')
            ->first();

        $profit = PlatformProfitTracker::whereDate('created_at', today())
            ->selectRaw('currency, SUM(amount) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency');

        return [
            'usdt'   => [
                'count'  => (int) ($usdt->count ?? 0),
            'volume' => \App\Services\MoneyService::formatToDecimals($usdt->volume ?? '0', 6),
            ],
            'inr'    => [
                'count'  => (int) ($inr->count ?? 0),
            'volume' => \App\Services\MoneyService::formatToDecimals($inr->volume ?? '0', 2),
            ],
            'profit' => [
            'usdt' => \App\Services\MoneyService::formatToDecimals($profit['USDT'] ?? '0', 6),
            'inr'  => \App\Services\MoneyService::formatToDecimals($profit['INR'] ?? '0', 2),
            ],
        ];
    }

    // ─── Recent Activity ──────────────────────────────────────

    private function getRecentActivity(): array
    {
        $payments = PaymentOrder::with('merchant:id,business_name')
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get(['id', 'uuid', 'merchant_id', 'currency', 'requested_amount',
                   'status', 'updated_at']);

        return $payments->map(fn($p) => [
            'type'     => 'payment',
            'id'       => $p->uuid,
            'merchant' => $p->merchant->business_name,
            'currency' => $p->currency,
            'amount'   => \App\Services\MoneyService::formatToDecimals($p->requested_amount, $p->currency === 'USDT' ? 6 : 2),
            'status'   => $p->status,
            'time'     => $p->updated_at,
        ])->toArray();
    }

    // ── Volume Report ─────────────────────────────────────────

    /**
     * FIX: Moved from inline closure.
     * FIX: Added input validation on date parameters.
     */
    public function volumeReport(Request $request): \Illuminate\Http\JsonResponse
    {
        // FIX: Validate date inputs — previous closure accepted any string
        $request->validate([
            'from' => ['nullable', 'date', 'before_or_equal:to'],
            'to'   => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $request->input('from', now()->startOfWeek()->toDateString());
        $to   = $request->input('to', now()->toDateString());

        $usdt = PaymentOrder::where('currency', 'USDT')
            ->whereIn('status', ['confirmed', 'completed'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count, SUM(requested_amount) as volume')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $inr = PaymentOrder::where('currency', 'INR')
            ->whereIn('status', ['confirmed', 'completed'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count, SUM(requested_amount) as volume')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'period' => ['from' => $from, 'to' => $to],
                'usdt'   => $usdt,
                'inr'    => $inr,
            ],
        ]);
    }

    // ── Revenue Report ────────────────────────────────────────

    /**
     * FIX: Moved from inline closure, added date validation.
     */
    public function revenueReport(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date', 'before_or_equal:to'],
            'to'   => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $request->input('from', now()->startOfWeek()->toDateString());
        $to   = $request->input('to', now()->toDateString());

        $revenue = PlatformProfitTracker::whereBetween('created_at', [$from, $to])
            ->selectRaw('service_type, profit_type, currency, SUM(amount) as total')
            ->groupBy('service_type', 'profit_type', 'currency')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'period'  => ['from' => $from, 'to' => $to],
                'revenue' => $revenue,
            ],
        ]);
    }

    // ── Merchant Report ───────────────────────────────────────

    /**
     * FIX: Moved from inline closure, added date validation.
     */
    public function merchantReport(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date', 'before_or_equal:to'],
            'to'   => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to   = $request->input('to', now()->toDateString());

        $data = PlatformProfitTracker::with('merchant:id,business_name')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('merchant_id, currency, SUM(amount) as total_profit')
            ->groupBy('merchant_id', 'currency')
            ->orderByDesc('total_profit')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    // ── Audit Logs ────────────────────────────────────────────

    /**
     * FIX: Moved from inline closure.
     */
    public function auditLogs(Request $request): \Illuminate\Http\JsonResponse
    {
        $logs = AdminAuditLog::with('admin:id,name,email')
            ->orderByDesc('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'logs' => $logs->map(fn($l) => [
                    'id'          => $l->id,
                    'admin'       => $l->admin->name,
                    'action'      => $l->action,
                    'entity_type' => $l->entity_type,
                    'entity_id'   => $l->entity_id,
                    'ip_address'  => $l->ip_address,
                    'created_at'  => $l->created_at,
                ]),
                'pagination' => [
                    'total'        => $logs->total(),
                    'current_page' => $logs->currentPage(),
                    'last_page'    => $logs->lastPage(),
                ],
            ],
        ]);
    }
}