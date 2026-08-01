<?php
// app/Http/Controllers/Merchant/DashboardController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\PaymentOrder;
use App\Models\Payout;
use App\Models\CreditQueue;
use App\Models\Conversion;
use App\Models\MerchantExchangeConfig;
use App\Services\RateService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(
        private RateService $rateService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        return response()->json([
            'success' => true,
            'data'    => [
                'wallet'           => $this->getWalletSummary($merchant),
                'today_stats'      => $this->getTodayStats($merchant),
                'pending_credits'  => $this->getPendingCredits($merchant),
                'recent_activity'  => $this->getRecentActivity($merchant),
                'rates'            => $this->getCurrentRates($merchant),
                'exchange_config'  => $this->getExchangeConfig($merchant),
                'onboarding'       => $this->getOnboardingStatus($merchant),
            ],
        ]);
    }

    // ─── Wallet Summary (both currencies, both merchant types) ─

    private function getWalletSummary(Merchant $merchant): array
    {
        $wallet = $merchant->settlementWallet;

        return [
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
        ];
    }

    // ─── Today Stats ──────────────────────────────────────────

    private function getTodayStats(Merchant $merchant): array
    {
        $today = today();

        // Payments (only relevant currency per account type)
        $paymentCurrency = $merchant->isInr() ? 'INR' : 'USDT';

        $payments = PaymentOrder::where('merchant_id', $merchant->id)
            ->where('currency', $paymentCurrency)
            ->whereDate('created_at', $today)
            ->selectRaw('
                COUNT(*) as total_count,
                SUM(CASE WHEN status IN ("confirmed","completed") THEN 1 ELSE 0 END) as confirmed_count,
                SUM(CASE WHEN status IN ("confirmed","completed") THEN requested_amount ELSE 0 END) as confirmed_volume,
                SUM(CASE WHEN status = "awaiting_payment" THEN 1 ELSE 0 END) as pending_count
            ')
            ->first();

        // Payouts (all currencies)
        $payouts = Payout::where('merchant_id', $merchant->id)
            ->whereDate('created_at', $today)
            ->where('status', 'completed')
            ->selectRaw('currency, COUNT(*) as count, SUM(gross_amount) as volume')
            ->groupBy('currency')
            ->get()
            ->keyBy('currency');

        // Conversions today
        $conversions = Conversion::where('merchant_id', $merchant->id)
            ->whereDate('created_at', $today)
            ->where('status', 'completed')
            ->selectRaw('
                from_currency,
                to_currency,
                COUNT(*) as count,
                SUM(from_amount) as total_from
            ')
            ->groupBy('from_currency', 'to_currency')
            ->get();

        return [
            'payments'    => [
                'currency'         => $paymentCurrency,
                'total'            => (int) ($payments->total_count ?? 0),
                'confirmed'        => (int) ($payments->confirmed_count ?? 0),
                'pending'          => (int) ($payments->pending_count ?? 0),
                'confirmed_volume' => \App\Services\MoneyService::formatToDecimals($payments->confirmed_volume ?? '0', $paymentCurrency === 'USDT' ? 6 : 2),
            ],
            'payouts'     => [
                'usdt' => [
                    'count'  => (int) ($payouts->get('USDT')?->count ?? 0),
                    'volume' => \App\Services\MoneyService::formatToDecimals($payouts->get('USDT')?->volume ?? '0', 6),
                ],
                'inr'  => [
                    'count'  => (int) ($payouts->get('INR')?->count ?? 0),
                    'volume' => \App\Services\MoneyService::formatToDecimals($payouts->get('INR')?->volume ?? '0', 2),
                ],
            ],
            'conversions' => $conversions->map(fn($c) => [
                'direction'  => "{$c->from_currency}→{$c->to_currency}",
                'count'      => (int) $c->count,
                'total_from' => \App\Services\MoneyService::formatToDecimals($c->total_from ?? '0', ($c->from_currency === 'USDT' ? 6 : 2)),
            ])->values(),
        ];
    }

    // ─── Pending Credits ──────────────────────────────────────

    private function getPendingCredits(Merchant $merchant): array
    {
        $pending = CreditQueue::where('merchant_id', $merchant->id)
            ->where('status', 'waiting')
            ->orderBy('batch_window')
            ->get()
            ->groupBy('currency')
            ->map(fn($items) => $items->map(fn($item) => [
                'amount'      => \App\Services\MoneyService::formatToDecimals($item->amount ?? '0', ($item->currency ?? 'USDT') === 'USDT' ? 6 : 2),
                'credit_at'   => $item->batch_window,
                'timing_type' => $item->timing_type,
                'payment_id'  => $item->payment_order_id,
            ]));

        return $pending->toArray();
    }

    // ─── Recent Activity ──────────────────────────────────────

    private function getRecentActivity(Merchant $merchant): array
    {
        $payments = PaymentOrder::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['uuid', 'merchant_order_id', 'currency',
                   'requested_amount', 'status', 'created_at', 'chain']);

        $payouts = Payout::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['uuid', 'currency', 'gross_amount', 'status', 'created_at']);

        $conversions = Conversion::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['uuid', 'from_currency', 'to_currency',
                   'from_amount', 'to_amount', 'status', 'created_at']);

        return [
            'payments' => $payments->map(fn($p) => [
                'id'       => $p->uuid,
                'order_id' => $p->merchant_order_id,
                'currency' => $p->currency,
                'amount'   => \App\Services\MoneyService::formatToDecimals($p->requested_amount ?? '0', $p->currency === 'USDT' ? 6 : 2),
                'status'   => $p->status,
                'chain'    => $p->chain,
                'created'  => $p->created_at,
            ])->values()->toArray(),

            'payouts' => $payouts->map(fn($p) => [
                'id'       => $p->uuid,
                'currency' => $p->currency,
                'amount'   => \App\Services\MoneyService::formatToDecimals($p->gross_amount ?? '0', $p->currency === 'USDT' ? 6 : 2),
                'status'   => $p->status,
                'created'  => $p->created_at,
            ])->values()->toArray(),

            'conversions' => $conversions->map(fn($c) => [
                'id'         => $c->uuid,
                'direction'  => "{$c->from_currency}→{$c->to_currency}",
                'from_amount'=> \App\Services\MoneyService::formatToDecimals($c->from_amount ?? '0', $c->from_currency === 'USDT' ? 6 : 2),
                'to_amount'  => \App\Services\MoneyService::formatToDecimals($c->to_amount ?? '0', $c->to_currency === 'USDT' ? 6 : 2),
                'status'     => $c->status,
                'created'    => $c->created_at,
            ])->values()->toArray(),
        ];
    }

    // ─── Current Rates ────────────────────────────────────────

    private function getCurrentRates(Merchant $merchant): array
    {
        try {
            $rate = $this->rateService->getCurrentRate();
            return [
                'usdt_inr' => [
                    'mid_rate'  => \App\Services\MoneyService::formatToDecimals($rate->mid_rate ?? '0', 6),
                    'buy_rate'  => \App\Services\MoneyService::formatToDecimals($rate->buy_rate ?? '0', 6),
                    'sell_rate' => \App\Services\MoneyService::formatToDecimals($rate->sell_rate ?? '0', 6),
                    'updated'   => $rate->valid_from,
                ],
            ];
        } catch (\Exception $e) {
            return ['usdt_inr' => null];
        }
    }

    // ─── Exchange Config (visible to both account types) ──────

    private function getExchangeConfig(Merchant $merchant): array
    {
        $config = MerchantExchangeConfig::where('merchant_id', $merchant->id)->first();

        return [
            'usdt_to_inr_enabled' => $config?->usdt_to_inr_enabled ?? true,
            'inr_to_usdt_enabled' => $config?->inr_to_usdt_enabled ?? true,
            'usdt_to_inr_min'     => \App\Services\MoneyService::formatToDecimals($config?->usdt_to_inr_min_amount ?? '10', 6),
                        'inr_to_usdt_min'     => \App\Services\MoneyService::formatToDecimals($config?->inr_to_usdt_min_amount ?? '500', 2),
        ];
    }

    // ─── Onboarding Status ────────────────────────────────────

    private function getOnboardingStatus(Merchant $merchant): array
    {
        // Common steps for both account types
        $steps = [
            'email_verified' => $merchant->isEmailVerified(),
            '2fa_enabled'    => $merchant->hasTwoFactor(),
        ];

        // INR specific
        if ($merchant->isInr()) {
            $steps['kyc_submitted'] = !is_null($merchant->kyc?->submitted_at);
            $steps['kyc_approved']  = $merchant->isKycApproved();
            $steps['bank_added']    = $merchant->bankAccounts()
                ->where('is_verified', true)->exists();
        }

        // USDT specific
        if ($merchant->isUsdt()) {
            $steps['wallet_added']    = $merchant->withdrawalAddresses()
                ->where('is_verified', true)->exists();
            $steps['wallet_assigned'] = $merchant->mainWalletAssignments()
                ->where('is_active', true)->exists();
        }

        // Shared: both account types should eventually set these up
        // for full exchange access
        $steps['has_bank_for_inr_withdrawal']  = $merchant->bankAccounts()
            ->where('is_verified', true)->where('is_active', true)->exists();
        $steps['has_wallet_for_usdt_withdrawal']= $merchant->withdrawalAddresses()
            ->where('is_verified', true)->where('is_active', true)->whereNull('deleted_at')
            ->exists();

        $coreSteps  = array_slice($steps, 0, $merchant->isInr() ? 4 : 3);
        $completed  = count(array_filter($steps));
        $total      = count($steps);

        return [
            'steps'      => $steps,
            'completed'  => $completed,
            'total'      => $total,
            'percentage' => $total > 0 ? round(($completed / $total) * 100) : 0,
            'is_complete'=> $completed === $total,
        ];
    }
}