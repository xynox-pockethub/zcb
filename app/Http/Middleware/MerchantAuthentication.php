<?php
// app/Http/Middleware/MerchantAuthentication.php
// Phone check removed

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MerchantAuthentication
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Check session auth
        if (!Auth::guard('merchant')->check()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'UNAUTHENTICATED',
                        'message' => 'Please login to continue',
                    ],
                ], 401);
            }
            return redirect()->route('merchant.login')
                             ->with('error', 'Please login to continue');
        }

        $merchant = Auth::guard('merchant')->user();

        // Banned
        if ($merchant->status === 'banned') {
            Auth::guard('merchant')->logout();
            return $this->accessDenied($request, 'Your account has been banned');
        }

        // Suspended
        if ($merchant->status === 'suspended') {
            return $this->accessDenied(
                $request,
                'Your account is suspended: ' . $merchant->suspension_reason
            );
        }

        // Email must be verified
        if (!$merchant->isEmailVerified()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'EMAIL_NOT_VERIFIED',
                        'message' => 'Please verify your email address',
                    ],
                ], 403);
            }
            return redirect()->route('merchant.verify.email');
        }

        $request->attributes->set('merchant', $merchant);

        return $next($request);
    }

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

        Auth::guard('merchant')->logout();
        return redirect()->route('merchant.login')->with('error', $message);
    }
}