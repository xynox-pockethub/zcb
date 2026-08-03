<?php
// app/Http/Controllers/Admin/MerchantController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantKyc;
use App\Models\MerchantExchangeConfig;
use App\Models\MerchantPayoutSetting;
use App\Models\MerchantSettlementTiming;
use App\Models\MerchantWithdrawalAddress;
use App\Models\Payout;
use App\Models\PaymentOrder;
use App\Models\Conversion;
use App\Models\MerchantSettlementWallet;
use App\Services\PaymentService;
use App\Services\MoneyService;
use Illuminate\Support\Facades\Log;
use App\Models\SettlementTimingAudit;
use App\Models\AdminAuditLog;
use App\Services\WalletService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class MerchantController extends Controller
{
    public function __construct(
        private WalletService       $walletService,
        private NotificationService $notificationService
    ) {}

    // ─── List Merchants ───────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $query = Merchant::withCount('paymentOrders')
            ->with(['kyc:merchant_id,status', 'settlementWallet'])
            ->orderByDesc('created_at');

        if ($request->filled('account_type')) {
            $query->where('account_type', $request->account_type);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('business_name', 'like', "%{$request->search}%")
                  ->orWhere('email', 'like', "%{$request->search}%");
            });
        }

        $merchants = $query->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'merchants'  => $merchants->map(fn($m) => $this->formatMerchant($m)),
                'pagination' => [
                    'total'        => $merchants->total(),
                    'current_page' => $merchants->currentPage(),
                    'last_page'    => $merchants->lastPage(),
                ],
            ],
        ]);
    }

    // ─── Get Merchant Detail ──────────────────────────────────

    public function show(Request $request, int $id): JsonResponse
    {
        $merchant = Merchant::with([
            'kyc', 'settlementWallet', 'bankAccounts',
            'withdrawalAddresses', 'payoutSettings',
            'exchangeConfig', 'settlementTiming',
            'mainWalletAssignments.mainWallet',
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data'    => $this->formatMerchantDetail($merchant),
        ]);
    }

    // ─── Update Merchant Profile ─────────────────────────────

    public function updateMerchant(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'account_type' => ['sometimes', 'in:inr,usdt'],
            'business_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', 'unique:merchants,email,' . $id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'in:active,suspended,banned'],
            'fee_inr_in_inr_out' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'fee_usdt_in_usdt_out' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'webhook_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);
        $oldValues = $merchant->only([
            'account_type',
            'business_name',
            'email',
            'phone',
            'country',
            'timezone',
            'status',
            'fee_inr_in_inr_out',
            'fee_usdt_in_usdt_out',
            'webhook_url',
            'webhook_secret',
        ]);

        $updates = $request->only([
            'account_type',
            'business_name',
            'email',
            'phone',
            'country',
            'timezone',
            'status',
            'fee_inr_in_inr_out',
            'fee_usdt_in_usdt_out',
            'webhook_url',
            'webhook_secret',
        ]);

        if (array_key_exists('status', $updates) && $updates['status'] === 'suspended') {
            $updates['suspension_reason'] = $request->input('suspension_reason', null);
            $updates['suspended_at'] = now();
            $updates['suspended_by'] = $admin->id;
        }

        if (array_key_exists('status', $updates) && $updates['status'] !== 'suspended') {
            $updates['suspension_reason'] = null;
            $updates['suspended_at'] = null;
            $updates['suspended_by'] = null;
        }

        $merchant->update($updates);

        $admin->log('merchant_profile_updated', [
            'entity_type' => 'merchant',
            'entity_id' => $merchant->id,
            'old_values' => $oldValues,
            'new_values' => $updates,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Merchant profile updated',
            'data' => $this->formatMerchantDetail($merchant->fresh()),
        ]);
    }

    // ─── Suspend Merchant ─────────────────────────────────────

    public function suspend(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);

        $merchant->update([
            'status'            => 'suspended',
            'suspension_reason' => $request->reason,
            'suspended_at'      => now(),
            'suspended_by'      => $admin->id,
        ]);

        $admin->log('merchant_suspended', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'new_values'  => ['status' => 'suspended', 'reason' => $request->reason],
        ]);

        $this->notificationService->sendEmail(
            $merchant,
            'security_alert',
            'Account Suspended',
            "Your account has been suspended.\n\nReason: {$request->reason}"
        );

        return response()->json([
            'success' => true,
            'message' => 'Merchant suspended',
        ]);
    }

    // ─── Unsuspend Merchant ───────────────────────────────────

    public function unsuspend(Request $request, int $id): JsonResponse
    {
        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);

        $merchant->update([
            'status'            => 'active',
            'suspension_reason' => null,
            'suspended_at'      => null,
            'suspended_by'      => null,
        ]);

        $admin->log('merchant_unsuspended', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Merchant unsuspended',
        ]);
    }

    // ─── KYC Review ───────────────────────────────────────────

    public function kycQueue(Request $request): JsonResponse
    {
        $kycs = MerchantKyc::with('merchant:id,business_name,email,account_type')
            ->where('status', 'submitted')
            ->orderBy('submitted_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'kycs'       => $kycs->map(fn($k) => [
                    'id'           => $k->id,
                    'merchant'     => [
                        'id'   => $k->merchant->id,
                        'name' => $k->merchant->business_name,
                        'email'=> $k->merchant->email,
                    ],
                    'full_name'    => $k->full_name,
                    'business_type'=> $k->business_type,
                    'submitted_at' => $k->submitted_at,
                    'resubmissions'=> $k->resubmission_count,
                ]),
                'pagination' => [
                    'total'        => $kycs->total(),
                    'current_page' => $kycs->currentPage(),
                    'last_page'    => $kycs->lastPage(),
                ],
            ],
        ]);
    }

    // ─── Approve KYC ──────────────────────────────────────────

    public function approveKyc(Request $request, int $merchantId): JsonResponse
    {
        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::with('kyc')->findOrFail($merchantId);

        if (!$merchant->kyc) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NO_KYC', 'message' => 'No KYC submission found'],
            ], 422);
        }

        $oldStatus = $merchant->kyc->status; // BUG FIX: capture before change

        \Illuminate\Support\Facades\DB::transaction(function () use ($merchant, $admin) {
            $merchant->kyc->update([
                'status'      => 'approved',
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
            ]);

            $this->walletService->assignMainWallets($merchant, 'kyc_approval');
        });

        // BUG FIX: include old_values and new_values
        $admin->log('kyc_approved', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'old_values'  => ['kyc_status' => $oldStatus],
            'new_values'  => ['kyc_status' => 'approved'],
        ]);

        $this->notificationService->sendEmail(
            $merchant,
            'kyc_update',
            'KYC Approved',
            "Congratulations! Your KYC has been approved. Your account is now fully active."
        );

        return response()->json(['success' => true, 'message' => 'KYC approved']);
    }

    // ─── Reject KYC ───────────────────────────────────────────

    public function rejectKyc(Request $request, int $merchantId): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::with('kyc')->findOrFail($merchantId);

        $merchant->kyc->update([
            'status'           => 'rejected',
            'reviewed_at'      => now(),
            'reviewed_by'      => $admin->id,
            'rejection_reason' => $request->reason,
        ]);

        $admin->log('kyc_rejected', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'new_values'  => ['reason' => $request->reason],
        ]);

        $this->notificationService->sendEmail(
            $merchant,
            'kyc_update',
            'KYC Rejected',
            "Your KYC has been rejected.\n\nReason: {$request->reason}\n\nYou may resubmit."
        );

        return response()->json([
            'success' => true,
            'message' => 'KYC rejected',
        ]);
    }

    // ─── Update Payout Settings ───────────────────────────────

    public function updatePayoutSettings(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'auto_approve_threshold_usdt' => ['sometimes', 'numeric', 'min:0'],
            'auto_approve_threshold_inr'  => ['sometimes', 'numeric', 'min:0'],
            'min_withdrawal_usdt'         => ['sometimes', 'numeric', 'min:0'],
            'min_withdrawal_inr'          => ['sometimes', 'numeric', 'min:0'],
            'max_withdrawal_usdt'         => ['sometimes', 'numeric', 'min:0'],
            'max_withdrawal_inr'          => ['sometimes', 'numeric', 'min:0'],
            'daily_limit_usdt'            => ['sometimes', 'numeric', 'min:0'],
            'daily_limit_inr'             => ['sometimes', 'numeric', 'min:0'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);

        $merchant->payoutSettings->update(array_merge(
            $request->only([
                'auto_approve_threshold_usdt',
                'auto_approve_threshold_inr',
                'min_withdrawal_usdt',
                'min_withdrawal_inr',
                'max_withdrawal_usdt',
                'max_withdrawal_inr',
                'daily_limit_usdt',
                'daily_limit_inr',
            ]),
            ['updated_by' => $admin->id]
        ));

        $admin->log('payout_settings_updated', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'new_values'  => $request->all(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payout settings updated',
        ]);
    }

    // ─── Update Settlement Timing ─────────────────────────────

    public function updateSettlementTiming(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'currency'          => ['required', 'in:USDT,INR'],
            'use_custom_timing' => ['required', 'boolean'],
            'timing_type'       => ['required_if:use_custom_timing,true',
                                    'in:instant,hourly,daily,weekly,manual'],
            'daily_cutoff_time' => ['required_if:timing_type,daily', 'date_format:H:i'],
            'weekly_day'        => ['required_if:timing_type,weekly', 'integer', 'min:1', 'max:7'],
            'weekly_time'       => ['required_if:timing_type,weekly', 'date_format:H:i'],
            'reason'            => ['sometimes', 'string', 'max:500'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);

        $timing = MerchantSettlementTiming::where('merchant_id', $merchant->id)
            ->where('currency', $request->currency)
            ->firstOrFail();

        $newTimingType = $request->input('timing_type', $timing->timing_type);

        // Record audit
        SettlementTimingAudit::create([
            'merchant_id'     => $merchant->id,
            'currency'        => $request->currency,
            'changed_by'      => $admin->id,
            'change_reason'   => $request->reason,
            'old_use_custom'  => $timing->use_custom_timing,
            'old_timing_type' => $timing->timing_type,
            'old_daily_cutoff'=> $timing->daily_cutoff_time,
            'old_weekly_day'  => $timing->weekly_day,
            'old_weekly_time' => $timing->weekly_time,
            'new_use_custom'  => $request->use_custom_timing,
            'new_timing_type' => $newTimingType,
            'new_daily_cutoff'=> $request->daily_cutoff_time,
            'new_weekly_day'  => $request->weekly_day,
            'new_weekly_time' => $request->weekly_time,
        ]);

        $timing->update([
            'use_custom_timing' => $request->use_custom_timing,
            'timing_type'       => $newTimingType,
            'daily_cutoff_time' => $request->daily_cutoff_time,
            'weekly_day'        => $request->weekly_day,
            'weekly_time'       => $request->weekly_time,
            'updated_by'        => $admin->id,
            'update_reason'     => $request->reason,
        ]);

        $admin->log('settlement_timing_updated', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Settlement timing updated',
            'data'    => [
                'merchant_id'      => $merchant->id,
                'currency'         => $request->currency,
                'use_custom_timing'=> (bool) $request->use_custom_timing,
                'timing_type'      => $newTimingType,
                'settlement_mode'  => $this->normalizeSettlementMode($newTimingType),
                'payout_destination'=> $this->resolvePayoutDestination($newTimingType),
                'ui_actions'       => $this->buildUiActions($newTimingType),
            ],
        ]);
    }

    private function normalizeSettlementMode(string $timingType): string
    {
        return match ($timingType) {
            'manual' => 'manual_release',
            'instant', 'hourly', 'daily', 'weekly' => 'auto_payout',
            default => 'auto_payout',
        };
    }

    private function resolvePayoutDestination(string $timingType): string
    {
        return match ($timingType) {
            'manual' => 'payout_wallet_placeholder',
            'instant', 'hourly', 'daily', 'weekly' => 'payout_wallet_placeholder',
            default => 'payout_wallet_placeholder',
        };
    }

    private function buildUiActions(string $timingType): array
    {
        if ($timingType === 'manual') {
            return [
                'manual_release',
                'bank_settlement',
            ];
        }

        return [
            'auto_payout',
            'bank_settlement',
        ];
    }

    // ─── Approve Payout ───────────────────────────────────────

    public function approvePayout(Request $request, int $payoutId): JsonResponse
    {
        $admin  = $request->attributes->get('admin');
        $payout = \App\Models\Payout::where('status', 'pending')
            ->where('requires_approval', true)
            ->findOrFail($payoutId);

        $payout->update([
            'status'      => 'approved',
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        $admin->log('payout_approved', [
            'entity_type' => 'payout',
            'entity_id'   => $payout->id,
        ]);

        // Process payout
        app(\App\Services\PayoutService::class)->processPayout($payout);

        return response()->json([
            'success' => true,
            'message' => 'Payout approved and processing',
        ]);
    }

    // ─── Reject Payout ────────────────────────────────────────

    public function rejectPayout(Request $request, int $payoutId): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $admin  = $request->attributes->get('admin');
        $payout = \App\Models\Payout::where('status', 'pending')
            ->where('requires_approval', true)
            ->findOrFail($payoutId);

        app(\App\Services\PayoutService::class)->reversePayout($payout, $request->reason);

        $payout->update([
            'status'           => 'rejected',
            'rejected_by'      => $admin->id,
            'rejection_reason' => $request->reason,
        ]);

        $admin->log('payout_rejected', [
            'entity_type' => 'payout',
            'entity_id'   => $payout->id,
            'new_values'  => ['reason' => $request->reason],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payout rejected and balance returned',
        ]);
    }

    // ─── Format Helpers ───────────────────────────────────────

    private function formatMerchant(Merchant $merchant): array
    {
        return [
            'id'           => $merchant->id,
            'business_name'=> $merchant->business_name,
            'email'        => $merchant->email,
            'account_type' => $merchant->account_type,
            'status'       => $merchant->status,
            'kyc_status'   => $merchant->kyc?->status,
            'usdt_balance' => \App\Services\MoneyService::formatToDecimals($merchant->settlementWallet?->usdt_available ?? '0', 6),
                        'inr_balance'  => \App\Services\MoneyService::formatToDecimals($merchant->settlementWallet?->inr_available ?? '0', 2),
            'created_at'   => $merchant->created_at,
        ];
    }

    private function formatMerchantDetail(Merchant $merchant): array
    {
        return [
            'id'                  => $merchant->id,
            'uuid'                => $merchant->uuid,
            'account_type'        => $merchant->account_type,
            'business_name'       => $merchant->business_name,
            'email'               => $merchant->email,
            'phone'               => $merchant->phone,
            'status'              => $merchant->status,
            'suspension_reason'   => $merchant->suspension_reason,
            'email_verified'      => $merchant->isEmailVerified(),
            'phone_verified'      => $merchant->isPhoneVerified(),
            'kyc'                 => $merchant->relationLoaded('kyc') ? $merchant->kyc : null,
            'wallet'              => $merchant->relationLoaded('settlementWallet') ? $merchant->settlementWallet : null,
            'bank_accounts'       => $merchant->relationLoaded('bankAccounts') ? $merchant->bankAccounts : null,
            'withdrawal_addresses'=> $merchant->relationLoaded('withdrawalAddresses') ? $merchant->withdrawalAddresses : null,
            'payout_settings'     => $merchant->relationLoaded('payoutSettings') ? $merchant->payoutSettings : null,
            'exchange_config'     => $merchant->relationLoaded('exchangeConfig') ? $merchant->exchangeConfig : null,
            'settlement_timing'   => $merchant->relationLoaded('settlementTiming') ? $merchant->settlementTiming : null,
            'wallet_assignments'  => $merchant->relationLoaded('mainWalletAssignments') ? $merchant->mainWalletAssignments : null,
            'created_at'          => $merchant->created_at,
        ];
    }

    public function adjustBalance(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'currency' => ['required', 'in:USDT,INR'],
            'type'     => ['required', 'in:credit,debit'],
            'amount'   => ['required', 'numeric', 'gt:0'],
            'reason'   => ['required', 'string', 'max:500'],
        ]);

        $admin    = $request->attributes->get('admin');
        $merchant = Merchant::findOrFail($id);

        \Illuminate\Support\Facades\DB::transaction(function () use (
            $merchant, $request, $admin
        ) {
            $wallet = \App\Models\MerchantSettlementWallet::where('merchant_id', $merchant->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currency    = strtolower($request->currency);
            $availField  = "{$currency}_available";
            // Use MoneyService to maintain precision
            $decimals = strtolower($request->currency) === 'usdt' ? 6 : 2;
            $amountStr = \App\Services\MoneyService::formatToDecimals($request->amount, $decimals);
            $entryType   = $request->type === 'credit'
                ? 'credit_admin_adjustment'
                : 'debit_admin_adjustment';

            // Read balance BEFORE changes as formatted string
            $balanceBeforeStr = \App\Services\MoneyService::formatToDecimals($wallet->$availField, $decimals);

            // Validate sufficient balance using bccomp
            if ($request->type === 'debit' && bccomp($balanceBeforeStr, $amountStr, $decimals) < 0) {
                throw new \InvalidArgumentException(
                    "Insufficient balance: available={$balanceBeforeStr}, requested={$amountStr}"
                );
            }

            // Use DB::statement with bound parameters instead
            if ($request->type === 'credit') {
                DB::statement(
                    "UPDATE merchant_settlement_wallets SET {$availField} = {$availField} + ? WHERE id = ?",
                    [$amountStr, $wallet->id]
                );
            } else {
                DB::statement(
                    "UPDATE merchant_settlement_wallets SET {$availField} = {$availField} - ? WHERE id = ?",
                    [$amountStr, $wallet->id]
                );
            }

            $wallet->refresh();
            $balanceAfterStr = \App\Services\MoneyService::formatToDecimals($wallet->$availField, $decimals);

            \App\Models\SettlementWalletLedger::create([
                'merchant_id'    => $merchant->id,
                'currency'       => $request->currency,
                'entry_type'     => $entryType,
                'amount'         => $amountStr,
                'balance_before' => $balanceBeforeStr,
                'balance_after'  => $balanceAfterStr,
                'reference_type' => 'admin_adjustment',
                'description'    => $request->reason,
                'created_by'     => 'admin:' . $admin->id,
            ]);
        });

        $admin->log('balance_adjusted', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'new_values'  => $request->only(['currency', 'type', 'amount', 'reason']),
        ]);

        return response()->json(['success' => true, 'message' => 'Balance adjusted']);
    }

    public function updateExchangeConfig(Request $request, int $id): JsonResponse
    {
        $request->validate([
            // USDT → INR (existing)
            'usdt_to_inr_enabled'         => ['sometimes', 'boolean'],
            'usdt_to_inr_rate_offset'     => ['sometimes', 'numeric'],
            'usdt_to_inr_spread_pct'      => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'usdt_to_inr_fee_type'        => ['sometimes', 'in:percentage,fixed,both'],
            'usdt_to_inr_fee_percentage'  => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'usdt_to_inr_fee_fixed'       => ['sometimes', 'numeric', 'min:0'],
            'usdt_to_inr_fee_deduct_from' => ['sometimes', 'in:input,output'],
            'usdt_to_inr_min_amount'      => ['sometimes', 'numeric', 'min:1'],
            'usdt_to_inr_settlement_mode' => ['sometimes', 'in:instant_pay,bank_settlement'],

            // INR → USDT (existing)
            'inr_to_usdt_enabled'         => ['sometimes', 'boolean'],
            'inr_to_usdt_rate_offset'     => ['sometimes', 'numeric'],
            'inr_to_usdt_spread_pct'      => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_usdt_fee_type'        => ['sometimes', 'in:percentage,fixed,both'],
            'inr_to_usdt_fee_percentage'  => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_usdt_fee_fixed'       => ['sometimes', 'numeric', 'min:0'],
            'inr_to_usdt_fee_deduct_from' => ['sometimes', 'in:input,output'],
            'inr_to_usdt_min_amount'      => ['sometimes', 'numeric', 'min:1'],

            // BNB → INR (new)
            'bnb_to_inr_enabled'          => ['sometimes', 'boolean'],
            'bnb_to_inr_rate_offset'      => ['sometimes', 'numeric'],
            'bnb_to_inr_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'bnb_to_inr_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'bnb_to_inr_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'bnb_to_inr_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'bnb_to_inr_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'bnb_to_inr_min_amount'       => ['sometimes', 'numeric', 'min:0.001'],

            // TRX → INR (new)
            'trx_to_inr_enabled'          => ['sometimes', 'boolean'],
            'trx_to_inr_rate_offset'      => ['sometimes', 'numeric'],
            'trx_to_inr_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'trx_to_inr_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'trx_to_inr_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'trx_to_inr_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'trx_to_inr_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'trx_to_inr_min_amount'       => ['sometimes', 'numeric', 'min:1'],

            // ETH → INR (new)
            'eth_to_inr_enabled'          => ['sometimes', 'boolean'],
            'eth_to_inr_rate_offset'      => ['sometimes', 'numeric'],
            'eth_to_inr_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'eth_to_inr_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'eth_to_inr_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'eth_to_inr_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'eth_to_inr_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'eth_to_inr_min_amount'       => ['sometimes', 'numeric', 'min:0.001'],
        
            // INR → BNB (new)
            'inr_to_bnb_enabled'          => ['sometimes', 'boolean'],
            'inr_to_bnb_rate_offset'      => ['sometimes', 'numeric'],
            'inr_to_bnb_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_bnb_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'inr_to_bnb_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_bnb_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'inr_to_bnb_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'inr_to_bnb_min_amount'       => ['sometimes', 'numeric', 'min:100'],

            // INR → TRX (new)
            'inr_to_trx_enabled'          => ['sometimes', 'boolean'],
            'inr_to_trx_rate_offset'      => ['sometimes', 'numeric'],
            'inr_to_trx_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_trx_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'inr_to_trx_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_trx_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'inr_to_trx_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'inr_to_trx_min_amount'       => ['sometimes', 'numeric', 'min:100'],

            // INR → ETH (new)
            'inr_to_eth_enabled'          => ['sometimes', 'boolean'],
            'inr_to_eth_rate_offset'      => ['sometimes', 'numeric'],
            'inr_to_eth_spread_pct'       => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_eth_fee_type'         => ['sometimes', 'in:percentage,fixed,both'],
            'inr_to_eth_fee_percentage'   => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'inr_to_eth_fee_fixed'        => ['sometimes', 'numeric', 'min:0'],
            'inr_to_eth_fee_deduct_from'  => ['sometimes', 'in:input,output'],
            'inr_to_eth_min_amount'       => ['sometimes', 'numeric', 'min:100'],
        ]);

        $removedPrefixes = [
            'bnb_to_inr_',
            'trx_to_inr_',
            'eth_to_inr_',
            'inr_to_bnb_',
            'inr_to_trx_',
            'inr_to_eth_',
        ];
        $unsupportedKeys = [];
        foreach (array_keys($request->all()) as $key) {
            foreach ($removedPrefixes as $prefix) {
                if (\Illuminate\Support\Str::startsWith($key, $prefix)) {
                    $unsupportedKeys[] = $key;
                    break;
                }
            }
        }
        if (!empty($unsupportedKeys)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'UNSUPPORTED_EXCHANGE_FIELDS',
                    'message' => 'Native coin exchange fields are no longer supported.',
                    'fields' => $unsupportedKeys,
                ],
            ], 422);
        }

        $admin    = $request->attributes->get('admin');
        $merchant = \App\Models\Merchant::findOrFail($id);
        $oldConfig= $merchant->exchangeConfig?->toArray();

        $merchant->exchangeConfig()->updateOrCreate(
            ['merchant_id' => $merchant->id],
            array_merge(
                $request->only([
                    // All 40 fields across 5 directions
                    'usdt_to_inr_enabled', 'usdt_to_inr_rate_offset', 'usdt_to_inr_spread_pct',
                    'usdt_to_inr_fee_type', 'usdt_to_inr_fee_percentage', 'usdt_to_inr_fee_fixed',
                    'usdt_to_inr_fee_deduct_from', 'usdt_to_inr_min_amount', 'usdt_to_inr_settlement_mode',
                    'inr_to_usdt_enabled', 'inr_to_usdt_rate_offset', 'inr_to_usdt_spread_pct',
                    'inr_to_usdt_fee_type', 'inr_to_usdt_fee_percentage', 'inr_to_usdt_fee_fixed',
                    'inr_to_usdt_fee_deduct_from', 'inr_to_usdt_min_amount',
                    'bnb_to_inr_enabled', 'bnb_to_inr_rate_offset', 'bnb_to_inr_spread_pct',
                    'bnb_to_inr_fee_type', 'bnb_to_inr_fee_percentage', 'bnb_to_inr_fee_fixed',
                    'bnb_to_inr_fee_deduct_from', 'bnb_to_inr_min_amount',
                    'trx_to_inr_enabled', 'trx_to_inr_rate_offset', 'trx_to_inr_spread_pct',
                    'trx_to_inr_fee_type', 'trx_to_inr_fee_percentage', 'trx_to_inr_fee_fixed',
                    'trx_to_inr_fee_deduct_from', 'trx_to_inr_min_amount',
                    'eth_to_inr_enabled', 'eth_to_inr_rate_offset', 'eth_to_inr_spread_pct',
                    'eth_to_inr_fee_type', 'eth_to_inr_fee_percentage', 'eth_to_inr_fee_fixed',
                    'eth_to_inr_fee_deduct_from', 'eth_to_inr_min_amount',
                    'inr_to_bnb_enabled', 'inr_to_bnb_rate_offset', 'inr_to_bnb_spread_pct',
                    'inr_to_bnb_fee_type', 'inr_to_bnb_fee_percentage', 'inr_to_bnb_fee_fixed',
                    'inr_to_bnb_fee_deduct_from', 'inr_to_bnb_min_amount',
                    'inr_to_trx_enabled', 'inr_to_trx_rate_offset', 'inr_to_trx_spread_pct',
                    'inr_to_trx_fee_type', 'inr_to_trx_fee_percentage', 'inr_to_trx_fee_fixed',
                    'inr_to_trx_fee_deduct_from', 'inr_to_trx_min_amount',
                    'inr_to_eth_enabled', 'inr_to_eth_rate_offset', 'inr_to_eth_spread_pct',
                    'inr_to_eth_fee_type', 'inr_to_eth_fee_percentage', 'inr_to_eth_fee_fixed',
                    'inr_to_eth_fee_deduct_from', 'inr_to_eth_min_amount',
                ]),
                ['updated_by' => $admin->id]
            )
        );

        $admin->log('exchange_config_updated', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'old_values'  => $oldConfig,
            'new_values'  => $request->all(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Exchange configuration updated',
            'data'    => $merchant->fresh()->exchangeConfig,
        ]);
    }

    public function settleConvertedInrBankSettlement(Request $request, string $conversionUuid): JsonResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'bank_reference' => ['sometimes', 'string', 'max:255'],
        ]);

        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($conversionUuid, $request, $admin) {
                $conversion = Conversion::where('uuid', $conversionUuid)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($conversion->from_currency !== 'USDT' || $conversion->to_currency !== 'INR') {
                    abort(422, 'Only USDT to INR conversions can be bank-settled.');
                }

                if (($conversion->payout_mode ?? null) !== 'bank_settlement') {
                    abort(422, 'This conversion is not in bank settlement mode.');
                }

                if (($conversion->payout_status ?? null) === 'settled') {
                    abort(409, 'This conversion is already settled.');
                }

                $wallet = MerchantSettlementWallet::where('merchant_id', $conversion->merchant_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $amount = MoneyService::formatToDecimals((string) $conversion->to_amount, 2);
                $pendingBefore = MoneyService::formatToDecimals((string) $wallet->inr_pending, 2);

                if (MoneyService::compare($pendingBefore, $amount, 2) < 0) {
                    abort(422, "Insufficient INR pending balance for settlement. Pending: {$pendingBefore}, required: {$amount}");
                }

                DB::statement(
                    'UPDATE merchant_settlement_wallets
                     SET inr_pending = inr_pending - ?,
                         inr_total_withdrawn = inr_total_withdrawn + ?
                     WHERE merchant_id = ?',
                    [$amount, $amount, $conversion->merchant_id]
                );

                $pendingAfter = MoneyService::sub($pendingBefore, $amount, 2);

                \App\Models\SettlementWalletLedger::create([
                    'merchant_id'    => $conversion->merchant_id,
                    'currency'       => 'INR',
                    'entry_type'     => 'debit_bank_settlement_out',
                    'amount'         => $amount,
                    'balance_before' => $pendingBefore,
                    'balance_after'  => $pendingAfter,
                    'reference_type' => 'conversion',
                    'reference_id'   => $conversion->id,
                    'reference_uuid' => $conversion->uuid,
                    'description'    => 'External bank settlement recorded by admin',
                    'created_by'     => 'admin:' . $admin->id,
                ]);

                $conversion->update([
                    'payout_status'     => 'settled',
                    'payout_reference'  => $request->bank_reference,
                    'payout_notes'      => $request->reason,
                    'payout_settled_at' => now(),
                ]);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Conversion not found'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], $e->getStatusCode());
        }

        $admin->log('conversion_bank_settlement_recorded', [
            'entity_type' => 'conversion',
            'new_values'  => [
                'conversion_uuid' => $conversionUuid,
                'reason' => $request->reason,
                'bank_reference' => $request->bank_reference ?? null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Conversion bank settlement recorded successfully.',
        ]);
    }

    // ── Manual Review Payout Queue ──────────────────────────

    public function manualReviewPayouts(Request $request): \Illuminate\Http\JsonResponse
    {
        $payouts = Payout::with([
                'merchant:id,business_name',
                'bankAccount:id,payout_id,account_number_masked',
                'blockchainTransaction:id,payout_id,tx_hash,status,error_message,retry_count',
            ])
            ->where('status', 'manual_review')
            ->orderByDesc('updated_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'payouts' => $payouts->map(fn($p) => [
                    'id'              => $p->id,
                    'uuid'            => $p->uuid,
                    'merchant'        => $p->merchant->business_name,
                    'currency'        => $p->currency,
                    'gross_amount'    => (string) $p->gross_amount,
                    'net_amount'      => (string) $p->net_amount,
                    'chain'           => $p->chain,
                    'destination'     => $p->to_wallet_address
                        ?? $p->bankAccount?->account_number_masked,
                    'failure_reason'  => $p->failure_reason,
                    'retry_count'     => $p->retry_count,
                    'max_retries'     => $p->max_retries,
                    'next_retry_at'   => $p->next_retry_at,
                    'tx_hash'         => $p->blockchainTransaction?->tx_hash,
                    'tx_status'       => $p->blockchainTransaction?->status,
                    'created_at'      => $p->created_at,
                    'updated_at'      => $p->updated_at,
                ]),
                'pagination' => [
                    'total'        => $payouts->total(),
                    'current_page' => $payouts->currentPage(),
                    'last_page'    => $payouts->lastPage(),
                ],
            ],
        ]);
    }

    public function resolveManualReviewPayout(Request $request, int $payoutId): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'action' => ['required', 'in:retry,reject'],
            'reason' => ['sometimes', 'string', 'max:500'],
        ]);

        $admin  = $request->attributes->get('admin');
        $payout = Payout::whereIn('status', ['manual_review', 'failed'])
            ->findOrFail($payoutId);

        if ($request->action === 'retry') {
            try {
                app(\App\Services\PayoutService::class)->retryPayoutForManualReview(
                    $payout,
                    (int) $admin->id,
                    $request->reason
                );

                $admin->log('payout_retried', [
                    'entity_type' => 'payout',
                    'entity_id'   => $payout->id,
                    'new_values'  => ['reason' => $request->reason],
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Payout retry re-queued for blockchain dispatch',
                ]);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => 'RETRY_FAILED', 'message' => $e->getMessage()],
                ], 422);
            }
        }

        $reason = $request->reason ?? 'Rejected by operator after manual review.';
        app(\App\Services\PayoutService::class)->reversePayout($payout, $reason);

        $payout->update([
            'status'           => 'reversed',
            'rejected_by'      => $admin->id,
            'rejection_reason' => $reason,
        ]);

        $admin->log('payout_manual_review_rejected', [
            'entity_type' => 'payout',
            'entity_id'   => $payout->id,
            'new_values'  => ['reason' => $reason],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payout rejected from manual review and funds were reversed',
        ]);
    }

    // ── Pending Payouts ───────────────────────────────────────

    /**
     * FIX: Moved from inline route closure.
     * FIX: Added eager loading for bankAccount (was N+1 in closure).
     */
    public function pendingPayouts(Request $request): \Illuminate\Http\JsonResponse
    {
        $payouts = Payout::with([
                'merchant:id,business_name',
                'bankAccount:id,payout_id,account_number_masked', // FIX: eager load
            ])
            ->where('status', 'pending')
            ->where('requires_approval', true)
            ->orderBy('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'payouts' => $payouts->map(fn($p) => [
                    'id'           => $p->id,
                    'uuid'         => $p->uuid,
                    'merchant'     => $p->merchant->business_name,
                    'currency'     => $p->currency,
                    'gross_amount' => (string) $p->gross_amount,
                    'net_amount'   => (string) $p->net_amount,
                    'chain'        => $p->chain,
                    // FIX: bankAccount now eager loaded — no N+1
                    'destination'  => $p->to_wallet_address
                        ?? $p->bankAccount?->account_number_masked,
                    'created_at'   => $p->created_at,
                ]),
                'pagination' => [
                    'total'        => $payouts->total(),
                    'current_page' => $payouts->currentPage(),
                    'last_page'    => $payouts->lastPage(),
                ],
            ],
        ]);
    }

    // ── Pending Withdrawal Addresses ──────────────────────────

    /**
     * FIX: Moved from inline route closure.
     */
    public function pendingAddresses(Request $request): \Illuminate\Http\JsonResponse
    {
        $addresses = MerchantWithdrawalAddress::with('merchant:id,business_name')
            ->where('is_verified', false)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => $addresses->map(fn($a) => [
                'id'         => $a->id,
                'merchant'   => $a->merchant->business_name,
                'chain'      => $a->chain,
                'address'    => $a->address,
                'label'      => $a->label,
                'created_at' => $a->created_at,
            ]),
        ]);
    }

    // ── Verify Withdrawal Address ─────────────────────────────

    /**
     * FIX: Moved from inline route closure.
     * Added: input validation, proper 404 handling.
     */
    public function verifyAddress(Request $request, int $id): \Illuminate\Http\JsonResponse
    {
        $admin   = $request->attributes->get('admin');
        $address = MerchantWithdrawalAddress::findOrFail($id);

        if ($address->is_verified) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'ALREADY_VERIFIED', 'message' => 'Address already verified'],
            ], 409);
        }

        $address->update([
            'is_verified' => true,
            'verified_at' => now(),
            'verified_by' => $admin->id,
        ]);

        $admin->log('withdrawal_address_verified', [
            'entity_type' => 'merchant_withdrawal_address',
            'entity_id'   => $address->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Address verified',
        ]);
    }

    // ── Late Payments List ────────────────────────────────────

    /**
     * FIX: Moved from inline route closure.
     */
    public function latePayments(Request $request): \Illuminate\Http\JsonResponse
    {
        $orders = PaymentOrder::with('merchant:id,business_name')
            ->where('status', 'late_payment')
            ->whereNull('late_payment_action')
            ->orderBy('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => $orders->map(fn($o) => [
                'id'          => $o->uuid,
                'merchant'    => $o->merchant->business_name,
                'amount'      => (string) $o->received_amount,
                'chain'       => $o->chain,
                'tx_hash'     => $o->payment_tx_hash,
                'expired_at'  => $o->expires_at,
                'received_at' => $o->updated_at,
            ]),
        ]);
    }

    // ── Credit Late Payment ───────────────────────────────────

    /**
     * FIX: Added DB transaction with lockForUpdate.
     *      Previous closure had a window where two admins clicking simultaneously
     *      could both pass the status check and double-credit the merchant.
     *      Now: lock → check action not taken → credit → commit atomically.
     */
    public function creditLatePayment(Request $request, string $uuid): \Illuminate\Http\JsonResponse
    {
        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($admin, $uuid) {
                // FIX: Lock the row first to prevent concurrent double-credit
                $order = PaymentOrder::where('uuid', $uuid)
                    ->where('status', 'late_payment')
                    ->lockForUpdate()
                    ->firstOrFail();

                // FIX: Guard against already-actioned late payments
                if ($order->late_payment_action !== null) {
                    abort(409, 'Late payment already actioned: ' . $order->late_payment_action);
                }

                $order->update([
                    'late_payment_action'     => 'credited',
                    'late_payment_handled_by' => $admin->id,
                    'late_payment_handled_at' => now(),
                ]);

                // handlePaymentConfirmed has its own internal lock — safe to call
                app(PaymentService::class)->handlePaymentConfirmed($order);

                $admin->log('late_payment_credited', [
                    'entity_type' => 'payment_order',
                    'entity_id'   => $order->id,
                ]);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Late payment not found'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'CONFLICT', 'message' => $e->getMessage()],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Late payment credited to merchant',
        ]);
    }

    // ── Ignore Late Payment ───────────────────────────────────

    /**
     * FIX: Added lock + idempotency guard (same issue as credit).
     */
    public function ignoreLatePayment(Request $request, string $uuid): \Illuminate\Http\JsonResponse
    {
        $admin = $request->attributes->get('admin');

        try {
            DB::transaction(function () use ($admin, $uuid) {
                $order = PaymentOrder::where('uuid', $uuid)
                    ->where('status', 'late_payment')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($order->late_payment_action !== null) {
                    abort(409, 'Late payment already actioned: ' . $order->late_payment_action);
                }

                $order->update([
                    'late_payment_action'     => 'ignored',
                    'late_payment_handled_by' => $admin->id,
                    'late_payment_handled_at' => now(),
                ]);

                $admin->log('late_payment_ignored', [
                    'entity_type' => 'payment_order',
                    'entity_id'   => $order->id,
                ]);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Late payment not found'],
            ], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'CONFLICT', 'message' => $e->getMessage()],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Late payment marked as ignored',
        ]);
    }

    /**
     * POST /admin/merchants/{id}/impersonate
     *
     * Generate a one-time impersonation token for logging into
     * the merchant's dashboard as them.
     *
     * Token:
     * - UUID stored in Redis
     * - 60 second TTL
     * - One-time use (deleted after login)
     * - Records admin_id for audit
     *
     * Frontend:
     * - Opens new window/tab to /merchant/impersonate/{token}
     * - Token auto-consumed, session created as merchant
     * - Merchant dashboard loads with impersonation banner
     *
     * Security:
     * - Only admin.auth middleware (session + 2FA)
     * - Audit log created
     * - Impersonated session flagged
     */
    public function impersonate(Request $request, int $id): JsonResponse
    {
        $admin    = $request->attributes->get('admin');
        $merchant = \App\Models\Merchant::findOrFail($id);

        // Cannot impersonate banned merchants
        if ($merchant->status === 'banned') {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'MERCHANT_BANNED',
                    'message' => 'Cannot impersonate a banned merchant account',
                ],
            ], 422);
        }

        // Generate one-time token
        $token = \Illuminate\Support\Str::uuid()->toString();

        // Store in Redis with 60s TTL
        \Illuminate\Support\Facades\Cache::put(
            "impersonate:{$token}",
            [
                'merchant_id' => $merchant->id,
                'admin_id'    => $admin->id,
                'admin_name'  => $admin->name,
                'created_at'  => now()->toIso8601String(),
            ],
            60 // 60 seconds
        );

        // Audit log
        $admin->log('merchant_impersonation_initiated', [
            'entity_type' => 'merchant',
            'entity_id'   => $merchant->id,
            'new_values'  => [
                'merchant_business_name' => $merchant->business_name,
                'merchant_email'         => $merchant->email,
                'impersonation_token'    => substr($token, 0, 8) . '...',
            ],
        ]);

        Log::info("Admin impersonation token generated", [
            'admin_id'    => $admin->id,
            'admin_name'  => $admin->name,
            'merchant_id' => $merchant->id,
            'token'       => substr($token, 0, 8) . '...',
        ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'impersonation_url' => url("/merchant/impersonate/{$token}"),
                'token'             => $token,
                'expires_in'        => 60,
                'merchant'          => [
                    'id'            => $merchant->id,
                    'business_name' => $merchant->business_name,
                    'email'         => $merchant->email,
                ],
            ],
        ]);
    }
}