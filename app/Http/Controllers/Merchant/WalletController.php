<?php
// app/Http/Controllers/Merchant/WalletController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Merchant\AddressRequest;
use App\Models\MerchantBankAccount;
use App\Models\MerchantWithdrawalAddress;
use App\Models\SystemSetting;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class WalletController extends Controller
{
    public function __construct(
        private TwoFactorService $twoFactorService
    ) {}

    // ─── List Withdrawal Addresses ────────────────────────────

    public function addresses(Request $request): JsonResponse
    {
        $merchant  = $request->attributes->get('merchant');
        $addresses = MerchantWithdrawalAddress::where('merchant_id', $merchant->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $addresses->map(fn($a) => $this->formatAddress($a)),
        ]);
    }

    // ─── Add Withdrawal Address ───────────────────────────────

    public function addAddress(AddressRequest $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        if (!Hash::check($request->password, $merchant->password)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_PASSWORD', 'message' => 'Incorrect password'],
            ], 422);
        }

        if ($merchant->hasTwoFactor()) {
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
        }

        $coolingHours    = SystemSetting::get('withdrawal_address_cooling_hours', 24);
        $isFirstForChain = !MerchantWithdrawalAddress::where('merchant_id', $merchant->id)
            ->where('chain', $request->chain)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        $address = MerchantWithdrawalAddress::create([
            'merchant_id'     => $merchant->id,
            'chain'           => $request->chain,
            'address'         => $request->address,
            'label'           => $request->label,
            'is_verified'     => false,
            'available_after' => now()->addHours($coolingHours),
            'is_primary'      => $isFirstForChain,
            'is_active'       => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Address added. Pending admin verification and 24-hour cooling period.',
            'data'    => $this->formatAddress($address),
        ], 201);
    }

    // ─── Set Primary Address ──────────────────────────────────

    public function setPrimary(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'two_fa_code' => ['required_if:has_2fa,true', 'nullable', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if ($merchant->hasTwoFactor()) {
            if (!$request->filled('two_fa_code')) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => '2FA_REQUIRED', 'message' => '2FA code required'],
                ], 422);
            }

            if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
                ], 422);
            }
        }

        $address = MerchantWithdrawalAddress::where('id', $id)
            ->where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->firstOrFail();

        MerchantWithdrawalAddress::where('merchant_id', $merchant->id)
            ->where('chain', $address->chain)
            ->whereNull('deleted_at')
            ->update(['is_primary' => false]);

        $address->update(['is_primary' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Primary address updated',
        ]);
    }

    // ─── Delete Address ───────────────────────────────────────

    public function deleteAddress(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'two_fa_code' => ['required_if:has_2fa,true', 'nullable', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if ($merchant->hasTwoFactor()) {
            if (!$request->filled('two_fa_code')) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => '2FA_REQUIRED', 'message' => '2FA code required'],
                ], 422);
            }

            if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
                ], 422);
            }
        }

        $address = MerchantWithdrawalAddress::where('id', $id)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        $hasActivePayout = \App\Models\Payout::where('withdrawal_address_id', $id)
            ->whereIn('status', ['approved', 'processing', 'in_transit'])
            ->exists();

        if ($hasActivePayout) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ADDRESS_IN_USE',
                    'message' => 'Cannot delete address with an active withdrawal in progress',
                ],
            ], 422);
        }

        $address->update([
            'is_active'  => false,
            'is_primary' => false,
            'deleted_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Address removed',
        ]);
    }

    // ─── List Bank Accounts ───────────────────────────────────

    public function bankAccounts(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $accounts = MerchantBankAccount::where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $accounts->map(fn($a) => $this->formatBankAccount($a)),
        ]);
    }

    // ─── Add Bank Account ─────────────────────────────────────

    public function addBankAccount(Request $request): JsonResponse
    {
        $request->validate([
            'account_holder_name' => ['required', 'string', 'max:255'],
            'account_number'      => ['required', 'string', 'min:9', 'max:18', 'regex:/^\d+$/'],
            'ifsc_code'           => ['required', 'string', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'bank_name'           => ['required', 'string', 'max:255'],
            'account_type'        => ['required', 'in:savings,current,od'],
            'label'               => ['sometimes', 'nullable', 'string', 'max:100'],
            'password'            => ['required', 'string'],
            'two_fa_code'         => ['nullable', 'string', 'size:6'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if (!Hash::check($request->password, $merchant->password)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_PASSWORD', 'message' => 'Incorrect password'],
            ], 422);
        }

        if ($merchant->hasTwoFactor()) {
            if (!$request->filled('two_fa_code')) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => '2FA_REQUIRED', 'message' => '2FA code required'],
                ], 422);
            }

            if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
                ], 422);
            }
        }

        $isFirst = !MerchantBankAccount::where('merchant_id', $merchant->id)
            ->where('is_active', true)
            ->exists();

        // FIX: Do NOT store raw account_number — only encrypted + masked
        $account = MerchantBankAccount::create([
            'merchant_id'              => $merchant->id,
            'label'                    => $request->label,
            'account_holder_name'      => $request->account_holder_name,
            'account_number_encrypted' => encrypt($request->account_number),
            'account_number_masked'    => 'XXXXXX' . substr($request->account_number, -4),
            'ifsc_code'                => strtoupper($request->ifsc_code),
            'bank_name'                => $request->bank_name,
            'account_type'             => $request->account_type,
            'is_primary'               => $isFirst,
            'is_active'                => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Bank account added. Verification in progress.',
            'data'    => $this->formatBankAccount($account),
        ], 201);
    }

    // ─── Format Helpers ───────────────────────────────────────

    private function formatAddress(MerchantWithdrawalAddress $address): array
    {
        return [
            'id'              => $address->id,
            'chain'           => $address->chain,
            'address'         => $address->address,
            'label'           => $address->label,
            'is_verified'     => $address->is_verified,
            'is_primary'      => $address->is_primary,
            'is_available'    => $address->isAvailable(),
            'cooling_hours'   => $address->coolingHoursRemaining(),
            'available_after' => $address->available_after,
            'created_at'      => $address->created_at,
        ];
    }

    private function formatBankAccount(MerchantBankAccount $account): array
    {
        return [
            'id'             => $account->id,
            'label'          => $account->label,
            'holder_name'    => $account->account_holder_name,
            'account_masked' => $account->account_number_masked,
            'ifsc'           => $account->ifsc_code,
            'bank_name'      => $account->bank_name,
            'account_type'   => $account->account_type,
            'is_verified'    => $account->is_verified,
            'is_primary'     => $account->is_primary,
            'verified_at'    => $account->verified_at,
        ];
    }
}