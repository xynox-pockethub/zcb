<?php
// app/Http/Controllers/Merchant/SecurityController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantLoginHistory;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class SecurityController extends Controller
{
    public function __construct(
        private TwoFactorService $twoFactorService
    ) {}

    // ═══════════════════════════════════════════════════════════
    // PASSWORD
    // ═══════════════════════════════════════════════════════════

    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'new_password'     => [
                'required',
                'string',
                'confirmed',
                Password::min(8)
                    ->letters()
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
        ]);

        $merchant = $request->attributes->get('merchant');

        if (!Hash::check($request->current_password, $merchant->password)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_PASSWORD',
                    'message' => 'Current password is incorrect',
                ],
            ], 422);
        }

        // If 2FA enabled, verify it too
        if ($merchant->hasTwoFactor()) {
            $request->validate([
                'two_fa_code' => ['required', 'string', 'size:6'],
            ]);

            if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'INVALID_2FA',
                        'message' => 'Invalid 2FA code',
                    ],
                ], 422);
            }
        }

        $merchant->update([
            'password' => Hash::make($request->new_password),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // 2FA SETUP — STEP 1: Get QR Code
    // ═══════════════════════════════════════════════════════════

    /**
     * GET /merchant/security/2fa/setup
     *
     * Returns:
     * {
     *   "secret": "JBSWY3DPEHPK3PXP",          ← for manual entry
     *   "qr_code_image": "data:image/svg+xml;base64,...",  ← for <img>
     *   "manual_entry": "JBSW Y3DP EHPK 3PXP"  ← spaced for readability
     * }
     *
     * Frontend:
     * 1. Display <img src="{qr_code_image}">
     * 2. Show manual_entry as text alternative
     * 3. Merchant scans with Google Authenticator
     * 4. Merchant enters 6-digit code
     * 5. POST to /2fa/enable with the code
     */
    public function setup2fa(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        // Don't allow setup if already enabled
        if ($merchant->hasTwoFactor()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ALREADY_ENABLED',
                    'message' => '2FA is already enabled. Disable it first to reconfigure.',
                ],
            ], 422);
        }

        $setupData = $this->twoFactorService->getSetupData($merchant);

        return response()->json([
            'success' => true,
            'data'    => [
                'secret'        => $setupData['secret'],
                'qr_code_image' => $setupData['qr_code_image'], // data:image/svg+xml;base64,...
                'manual_entry'  => $setupData['manual_entry'],  // spaced secret
                'instructions'  => [
                    '1' => 'Open Google Authenticator on your phone',
                    '2' => 'Tap + → Scan a QR code',
                    '3' => 'Scan the QR code shown above',
                    '4' => 'Alternatively, choose Enter a setup key and type the manual code',
                    '5' => 'Enter the 6-digit code from the app to confirm setup',
                ],
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // 2FA ENABLE — STEP 2: Confirm with Code
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /merchant/security/2fa/enable
     * Body: { "code": "123456" }
     *
     * Returns recovery codes (shown ONCE — merchant must save them).
     */
    public function enable2fa(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if ($merchant->hasTwoFactor()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ALREADY_ENABLED',
                    'message' => '2FA is already enabled',
                ],
            ], 422);
        }

        $recoveryCodes = $this->twoFactorService->enable($merchant, $request->code);

        if ($recoveryCodes === null) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_CODE',
                    'message' => 'Invalid verification code. Please try again.',
                ],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => '2FA enabled successfully',
            'data'    => [
                'recovery_codes' => $recoveryCodes,
                'warning'        => 'IMPORTANT: Save these recovery codes now. ' .
                                    'They will not be shown again. ' .
                                    'Each code can only be used once.',
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // 2FA DISABLE
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /merchant/security/2fa/disable
     * Body: { "code": "123456" }
     */
    public function disable2fa(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if (!$merchant->hasTwoFactor()) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_ENABLED', 'message' => '2FA is not enabled'],
            ], 422);
        }

        if ($this->twoFactorService->isLocked($merchant)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_LOCKED',
                    'message' => 'Too many failed attempts. Try again later.',
                ],
            ], 429);
        }

        if (!$this->twoFactorService->disable($merchant, $request->code)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_CODE', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => '2FA disabled',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // RECOVERY CODES
    // ═══════════════════════════════════════════════════════════

    /**
     * GET /merchant/security/2fa/recovery-codes/count
     * Returns how many recovery codes remain (not the codes themselves).
     */
    public function recoveryCodesCount(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $count    = $this->twoFactorService->getRemainingCodesCount($merchant);

        return response()->json([
            'success' => true,
            'data'    => [
                'remaining' => $count,
                'warning'   => $count <= 2
                    ? 'You are running low on recovery codes. Regenerate them now.'
                    : null,
            ],
        ]);
    }

    /**
     * POST /merchant/security/2fa/recovery-codes
     * Body: { "code": "123456" }
     * Regenerates all recovery codes. Old codes immediately invalid.
     */
    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = $request->attributes->get('merchant');

        if ($this->twoFactorService->isLocked($merchant)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_LOCKED',
                    'message' => 'Too many failed attempts',
                ],
            ], 429);
        }

        $codes = $this->twoFactorService->regenerateRecoveryCodes(
            $merchant,
            $request->code
        );

        if ($codes === null) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_CODE', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Recovery codes regenerated',
            'data'    => [
                'recovery_codes' => $codes,
                'warning'        => 'Old recovery codes are now invalid. Save these new ones.',
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // 2FA STATUS
    // ═══════════════════════════════════════════════════════════

    /**
     * GET /merchant/security/2fa/status
     */
    public function twoFaStatus(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        return response()->json([
            'success' => true,
            'data'    => [
                'enabled'             => $merchant->hasTwoFactor(),
                'enabled_at'          => $merchant->twoFactorAuth?->enabled_at,
                'recovery_codes_left' => $merchant->hasTwoFactor()
                    ? $this->twoFactorService->getRemainingCodesCount($merchant)
                    : null,
                'is_locked'           => $this->twoFactorService->isLocked($merchant),
                'lock_remaining_sec'  => $this->twoFactorService->lockRemainingSeconds($merchant),
            ],
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    // LOGIN HISTORY
    // ═══════════════════════════════════════════════════════════

    public function loginHistory(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $history = MerchantLoginHistory::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'history'    => $history->map(fn($h) => [
                    'ip_address'     => $h->ip_address,
                    'country'        => $h->country,
                    'city'           => $h->city,
                    'user_agent'     => $h->user_agent,
                    'status'         => $h->status,
                    'failure_reason' => $h->failure_reason,
                    'created_at'     => $h->created_at,
                ]),
                'pagination' => [
                    'total'        => $history->total(),
                    'current_page' => $history->currentPage(),
                    'last_page'    => $history->lastPage(),
                ],
            ],
        ]);
    }
}