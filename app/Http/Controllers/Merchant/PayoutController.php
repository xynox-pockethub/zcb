<?php
// app/Http/Controllers/Merchant/PayoutController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Merchant\WithdrawalRequest;
use App\Models\MerchantBankAccount;
use App\Models\Payout;
use App\Services\MoneyService;
use App\Services\PayoutService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PayoutController extends Controller
{
    public function __construct(
        private PayoutService    $payoutService,
        private TwoFactorService $twoFactorService
    ) {}

    // ─── List Payouts ─────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $query = Payout::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('currency')) {
            $query->where('currency', strtoupper($request->currency));
        }
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        $payouts = $query->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'payouts'    => $payouts->map(fn($p) => $this->formatPayout($p)),
                'pagination' => [
                    'total'        => $payouts->total(),
                    'per_page'     => $payouts->perPage(),
                    'current_page' => $payouts->currentPage(),
                    'last_page'    => $payouts->lastPage(),
                ],
            ],
        ]);
    }

    // ─── Create Withdrawal ────────────────────────────────────

    public function store(WithdrawalRequest $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $currency = strtoupper($request->currency);

        if (!$merchant->hasTwoFactor()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_REQUIRED',
                    'message' => 'Please enable 2FA before making withdrawals',
                ],
            ], 403);
        }

        if ($this->twoFactorService->isLocked($merchant)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => '2FA_LOCKED', 'message' => 'Too many failed 2FA attempts'],
            ], 429);
        }

        if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        $data = [
            'currency' => $currency,
            'amount'   => $request->amount,
        ];

        if (in_array($currency, ['USDT', 'BNB', 'TRX', 'ETH'], true)) {
            $mainWallet = $merchant->getMainWalletForChain($request->chain);

            if (!$mainWallet) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'NO_WALLET',
                        'message' => "No wallet configured for {$request->chain}",
                    ],
                ], 422);
            }

            $data['chain']                 = $request->chain;
            $data['wallet_address']        = $request->address ?? null;
            $data['withdrawal_address_id'] = $request->withdrawal_address_id;
            $data['main_wallet_id']        = $mainWallet->id;

            if (!$data['wallet_address'] && $data['withdrawal_address_id']) {
                $addr = \App\Models\MerchantWithdrawalAddress::find($data['withdrawal_address_id']);
                $data['wallet_address'] = $addr?->address;
            }
        }

        if ($currency === 'INR') {
            $data['bank_account_id'] = $request->bank_account_id;

            $bankAccount = MerchantBankAccount::where('id', $request->bank_account_id)
                ->where('merchant_id', $merchant->id)
                ->where('is_verified', true)
                ->where('is_active', true)
                ->first();

            if (!$bankAccount) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'NO_BANK_ACCOUNT',
                        'message' => 'No verified bank account found.',
                    ],
                ], 422);
            }
        }

        try {
            $payout = $this->payoutService->createPayout($merchant, $data, true);

            return response()->json([
                'success' => true,
                'message' => $payout->requires_approval
                    ? 'Withdrawal submitted for admin approval'
                    : 'Withdrawal is being processed',
                'data' => $this->formatPayout($payout),
            ], 201);

        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], 422);
        }
    }

    // ─── Get Payout Detail ────────────────────────────────────

    public function show(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $payout = Payout::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => $this->formatPayout($payout, true),
        ]);
    }

    // ─── Format Helper ────────────────────────────────────────

    // FIX: Use MoneyService::formatToDecimals instead of raw (float) cast
    private function formatPayout(Payout $payout, bool $detailed = false): array
    {
        $decimals = in_array($payout->currency, ['USDT', 'TRX'], true)
            ? 6
            : (in_array($payout->currency, ['BNB', 'ETH'], true) ? 18 : 2);

        $data = [
            'id'                => $payout->uuid,
            'currency'          => $payout->currency,
            'gross_amount'      => MoneyService::formatToDecimals($payout->gross_amount, $decimals),
            'gas_fee'           => MoneyService::formatToDecimals($payout->gas_fee, $decimals),
            'net_amount'        => MoneyService::formatToDecimals($payout->net_amount, $decimals),
            'status'            => $payout->status,
            'requires_approval' => $payout->requires_approval,
            'created_at'        => $payout->created_at,
            'completed_at'      => $payout->completed_at,
        ];

        if (in_array($payout->currency, ['USDT', 'BNB', 'TRX', 'ETH'], true)) {
            $data['chain']      = $payout->chain;
            $data['to_address'] = $payout->to_wallet_address;
        }

        if ($payout->currency === 'INR') {
            $data['bank_account'] = $payout->bankAccount
                ? $payout->bankAccount->account_number_masked
                : null;
        }

        if ($detailed) {
            $data['failure_reason']   = $payout->failure_reason;
            $data['retry_count']      = $payout->retry_count;
            $data['rejection_reason'] = $payout->rejection_reason;

            if (in_array($payout->currency, ['USDT', 'BNB', 'TRX', 'ETH'], true) && $payout->blockchainTransaction) {
                $data['tx_hash'] = $payout->blockchainTransaction->tx_hash;
            }
        }

        return $data;
    }
}