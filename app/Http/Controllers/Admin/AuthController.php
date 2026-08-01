<?php
// app/Http/Controllers/Admin/AuthController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LoginRequest;
use App\Models\AdminUser;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        private TwoFactorService $twoFactorService
    ) {}

    // ─── Admin Login ──────────────────────────────────────────

    public function login(LoginRequest $request): JsonResponse
    {
        $admin = AdminUser::where('email', $request->email)->first();

        if (!$admin || !Hash::check($request->password, $admin->password)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid credentials'],
            ], 401);
        }

        if (!$admin->is_active) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'DISABLED', 'message' => 'Admin account is disabled'],
            ], 403);
        }

        Auth::guard('admin')->login($admin);

        $admin->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        $admin->log('admin_login');

        // 2FA required
        if ($admin->two_fa_enabled) {
            return response()->json([
                'success' => true,
                'data'    => ['requires_2fa' => true],
            ]);
        }

        session(['admin_2fa_verified' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data'    => ['requires_2fa' => false],
        ]);
    }

    // ─── Verify Admin 2FA ─────────────────────────────────────

    public function verify2fa(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        $admin = Auth::guard('admin')->user();

        if (!$admin) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_AUTHENTICATED', 'message' => 'Please login first'],
            ], 401);
        }

        // FIX: Rate limit admin 2FA attempts
        $failKey = "admin_2fa_fails:{$admin->id}";
        $fails   = \Illuminate\Support\Facades\Cache::get($failKey, 0);

        if ($fails >= 5) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => '2FA_LOCKED', 'message' => 'Too many failed attempts'],
            ], 429);
        }

        $secret   = $admin->getTwoFaSecret();
        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $valid     = $google2fa->verifyKey($secret, $request->code, 1);

        if (!$valid) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        session(['admin_2fa_verified' => true]);
        $admin->log('admin_2fa_verified');

        return response()->json([
            'success' => true,
            'message' => 'Authentication complete',
        ]);
    }

    // ─── Admin Logout ─────────────────────────────────────────

    public function logout(Request $request): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        $admin?->log('admin_logout');

        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => 'Logged out',
        ]);
    }
}