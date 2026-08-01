<?php
// app/Http/Controllers/Merchant/ApiKeyController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantApiKey;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ApiKeyController extends Controller
{
    public function __construct(
        private TwoFactorService $twoFactorService
    ) {}

    // ─── List API Keys ────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $keys     = MerchantApiKey::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $keys->map(fn($k) => $this->formatKey($k)),
        ]);
    }

    // ─── Create API Key ───────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'label'              => ['sometimes', 'string', 'max:100'],
            'can_create_payment' => ['sometimes', 'boolean'],
            'can_read_payment'   => ['sometimes', 'boolean'],
            'can_read_balance'   => ['sometimes', 'boolean'],
            'allowed_ips'        => ['sometimes', 'nullable', 'array'],
            'allowed_ips.*'      => ['ip'],
        ]);

        $merchant  = $request->attributes->get('merchant');
        $apiKey    = Str::random(64);
        $apiSecret = Str::random(128);

        // FIX: Use correct column name api_secret_encrypted
        $key = MerchantApiKey::create([
            'merchant_id'        => $merchant->id,
            'label'              => $request->input('label', 'API Key'),
            'api_key'            => $apiKey,
            'api_secret_encrypted' => encrypt($apiSecret),
            'api_secret_preview' => substr($apiSecret, 0, 8),
            'can_create_payment' => $request->input('can_create_payment', true),
            'can_read_payment'   => $request->input('can_read_payment', true),
            'can_read_balance'   => $request->input('can_read_balance', true),
            'allowed_ips'        => $request->input('allowed_ips'),
            'version'            => 1,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'API key created. Store the secret securely — it will not be shown again.',
            'data'    => array_merge($this->formatKey($key), [
                'api_key'    => $apiKey,
                'api_secret' => $apiSecret,
            ]),
        ], 201);
    }

    // ─── Rotate API Key ───────────────────────────────────────

    public function rotate(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'password'    => ['required', 'string'],
            'two_fa_code' => ['required_if:has_2fa,true', 'nullable', 'string', 'size:6'],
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

        $key = MerchantApiKey::where('id', $id)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        $newApiKey    = Str::random(64);
        $newApiSecret = Str::random(128);

        // FIX: Use correct column name api_secret_encrypted
        $key->update([
            'api_key'              => $newApiKey,
            'api_secret_encrypted' => encrypt($newApiSecret),
            'api_secret_preview'   => substr($newApiSecret, 0, 8),
            'version'              => $key->version + 1,
            'rotated_at'           => now(),
            'rotated_by'           => 'merchant',
        ]);

        app(\App\Services\NotificationService::class)->sendApiKeyRotatedAlert(
            $merchant, $key->label, 'rotated'
        );

        return response()->json([
            'success' => true,
            'message' => 'API key rotated. Update your integration with the new credentials.',
            'data'    => array_merge($this->formatKey($key->fresh()), [
                'api_key'    => $newApiKey,
                'api_secret' => $newApiSecret,
            ]),
        ]);
    }

    // ─── Revoke API Key ───────────────────────────────────────

    public function revoke(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'password'    => ['required', 'string'],
            'two_fa_code' => ['required_if:has_2fa,true', 'nullable', 'string', 'size:6'],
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

        $key = MerchantApiKey::where('id', $id)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        $key->update(['is_active' => false]);

        app(\App\Services\NotificationService::class)->sendApiKeyRotatedAlert(
            $merchant, $key->label, 'revoked'
        );

        return response()->json([
            'success' => true,
            'message' => 'API key revoked',
        ]);
    }

    // ─── Format Helper ────────────────────────────────────────

    private function formatKey(MerchantApiKey $key): array
    {
        return [
            'id'                 => $key->id,
            'label'              => $key->label,
            'api_key_preview'    => substr($key->api_key, 0, 8) . '...',
            'api_secret_preview' => $key->api_secret_preview . '...',
            'version'            => $key->version,
            'is_active'          => $key->is_active,
            'can_create_payment' => $key->can_create_payment,
            'can_read_payment'   => $key->can_read_payment,
            'can_read_balance'   => $key->can_read_balance,
            'allowed_ips'        => $key->allowed_ips,
            'last_used_at'       => $key->last_used_at,
            'created_at'         => $key->created_at,
            'rotated_at'         => $key->rotated_at,
        ];
    }
}