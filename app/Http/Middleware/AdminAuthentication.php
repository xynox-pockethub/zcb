<?php
// app/Http/Middleware/AdminAuthentication.php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminAuthentication
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Step 1: Check admin session
        if (!Auth::guard('admin')->check()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'UNAUTHENTICATED',
                        'message' => 'Admin authentication required',
                    ],
                ], 401);
            }
            return redirect()->route('admin.login');
        }

        $admin = Auth::guard('admin')->user();

        // Step 2: Check admin is active
        if (!$admin->is_active) {
            Auth::guard('admin')->logout();
            return $this->accessDenied($request, 'Admin account is disabled');
        }

        // Step 3: Check 2FA verified for this session
        if ($admin->two_fa_enabled && !session('admin_2fa_verified')) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => '2FA_REQUIRED',
                        'message' => '2FA verification required',
                    ],
                ], 403);
            }
            return redirect()->route('admin.2fa.verify');
        }

        // Attach admin to request
        $request->attributes->set('admin', $admin);

        return $next($request);
    }

    // ─── Helpers ──────────────────────────────────────────────

    private function accessDenied(Request $request, string $message): mixed
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ACCESS_DENIED',
                    'message' => $message,
                ],
            ], 403);
        }

        return redirect()->route('admin.login')->with('error', $message);
    }
}