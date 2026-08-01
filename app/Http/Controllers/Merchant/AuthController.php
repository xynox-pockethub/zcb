<?php
// app/Http/Controllers/Merchant/AuthController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Merchant\RegisterRequest;
use App\Http\Requests\Merchant\LoginRequest;
use App\Models\Merchant;
use App\Models\MerchantEmailVerification;
use App\Models\MerchantSettlementWallet;
use App\Models\MerchantPayoutSetting;
use App\Models\MerchantNotificationPreference;
use App\Models\MerchantExchangeConfig;
use App\Models\MerchantSettlementTiming;
use App\Models\MerchantTwoFactorAuth;
use App\Models\MerchantApiKey;
use App\Models\MerchantLoginHistory;
use App\Models\SystemSetting;
use App\Services\WalletService;
use App\Services\TwoFactorService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function __construct(
        private WalletService       $walletService,
        private TwoFactorService    $twoFactorService,
        private NotificationService $notificationService
    ) {}

    // ─── Register ─────────────────────────────────────────────

    public function register(RegisterRequest $request): JsonResponse
    {
        $merchant = DB::transaction(function () use ($request) {

            $merchant = Merchant::create([
                'uuid'          => Str::uuid(),
                'account_type'  => $request->account_type,
                'business_name' => $request->business_name,
                'email'         => $request->email,
                'phone'         => $request->phone ?? null,
                'password'      => Hash::make($request->password),
                'country'       => $request->country ?? 'India',
                'status'        => 'active',
            ]);

            MerchantSettlementWallet::create(['merchant_id' => $merchant->id]);
            MerchantPayoutSetting::create(['merchant_id' => $merchant->id]);
            MerchantNotificationPreference::create(['merchant_id' => $merchant->id]);
            MerchantExchangeConfig::create(['merchant_id' => $merchant->id]);

            foreach (['USDT', 'INR'] as $currency) {
                MerchantSettlementTiming::create([
                    'merchant_id'       => $merchant->id,
                    'currency'          => $currency,
                    'use_custom_timing' => false,
                    'timing_type'       => 'hourly',
                ]);
            }

            // 2FA record (disabled by default)
            // FIX: Pass raw secret — mutator encrypts it
            MerchantTwoFactorAuth::create([
                'merchant_id' => $merchant->id,
                'secret'      => Str::random(32),
                'is_enabled'  => false,
            ]);

            // Generate API key pair
            $apiKey    = Str::random(64);
            $apiSecret = Str::random(128);

            // FIX: Use correct column name api_secret_encrypted
            MerchantApiKey::create([
                'merchant_id'          => $merchant->id,
                'label'                => 'Default',
                'api_key'              => $apiKey,
                'api_secret_encrypted' => encrypt($apiSecret),
                'api_secret_preview'   => substr($apiSecret, 0, 8),
                'version'              => 1,
            ]);

            // Store credentials for one-time display (10 min TTL)
            Cache::put(
                "api_credentials:{$merchant->id}",
                ['api_key' => $apiKey, 'api_secret' => $apiSecret],
                now()->addMinutes(10)
            );

            return $merchant;
        });

        $this->sendEmailOtp($merchant);

        return response()->json([
            'success' => true,
            'message' => 'Account created. Please verify your email to continue.',
            'data'    => [
                'merchant_id'  => $merchant->id,
                'uuid'         => $merchant->uuid,
                'account_type' => $merchant->account_type,
                'email'        => $merchant->email,
                'next_step'    => 'email_verification',
            ],
        ], 201);
    }

    // ─── Send Email OTP ───────────────────────────────────────

    private function sendEmailOtp(Merchant $merchant): void
    {
        MerchantEmailVerification::where('merchant_id', $merchant->id)
            ->whereNull('verified_at')
            ->update(['expires_at' => now()]);

        $otp   = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = hash('sha256', $otp . $merchant->email . now()->timestamp);

        MerchantEmailVerification::create([
            'merchant_id' => $merchant->id,
            'token'       => $token,
            'expires_at'  => now()->addMinutes(30),
        ]);

        Cache::put("email_otp:{$merchant->id}", $otp, now()->addMinutes(30));

        $this->notificationService->sendEmailDirect(
            $merchant->email,
            $merchant->business_name,
            'Verify Your Email — ' . config('app.name'),
            $this->buildOtpEmailBody($merchant, $otp)
        );
    }

    private function buildOtpEmailBody(Merchant $merchant, string $otp): string
    {
        return "Dear {$merchant->business_name},\n\n" .
               "Your email verification OTP is:\n\n" .
               "  {$otp}\n\n" .
               "This OTP is valid for 30 minutes.\n\n" .
               "If you did not create an account, please ignore this email.\n\n" .
               "Thank you,\n" .
               config('app.name');
    }

    // ─── Verify Email ─────────────────────────────────────────

    public function verifyEmail(Request $request): JsonResponse
    {
        $request->validate([
            'merchant_id' => ['required', 'integer'],
            'otp'         => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant = Merchant::findOrFail($request->merchant_id);

        if ($merchant->isEmailVerified()) {
            return response()->json([
                'success' => true,
                'message' => 'Email already verified',
                'data'    => $this->nextStepAfterVerify($merchant),
            ]);
        }

        $cachedOtp = Cache::get("email_otp:{$merchant->id}");

        if (!$cachedOtp || $cachedOtp !== $request->otp) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_OTP',
                    'message' => 'Invalid or expired OTP',
                ],
            ], 422);
        }

        DB::transaction(function () use ($merchant) {
            $merchant->update(['email_verified_at' => now()]);

            MerchantEmailVerification::where('merchant_id', $merchant->id)
                ->whereNull('verified_at')
                ->update(['verified_at' => now()]);
        });

        Cache::forget("email_otp:{$merchant->id}");

        if ($merchant->isUsdt()) {
            try {
                $this->walletService->assignMainWallets($merchant, 'registration');
            } catch (\Exception $e) {
                \Log::error(
                    "Wallet assignment failed for #{$merchant->id}: " . $e->getMessage()
                );
            }
        }

        // Send welcome email
        $this->notificationService->sendWelcomeEmail($merchant);

        $credentials = Cache::pull("api_credentials:{$merchant->id}");

        $response = [
            'success' => true,
            'message' => 'Email verified successfully. Your account is now active.',
            'data'    => $this->nextStepAfterVerify($merchant),
        ];

        if ($credentials) {
            $response['data']['api_credentials'] = [
                'api_key'    => $credentials['api_key'],
                'api_secret' => $credentials['api_secret'],
                'note'       => 'Store these securely. API secret will not be shown again.',
            ];
        }

        return response()->json($response);
    }

    private function nextStepAfterVerify(Merchant $merchant): array
    {
        return [
            'account_type' => $merchant->account_type,
            'next_step'    => $merchant->isInr() ? 'kyc_submission' : 'ready',
        ];
    }

    // ─── Resend Email OTP ─────────────────────────────────────

    public function resendEmailOtp(Request $request): JsonResponse
    {
        $request->validate([
            'merchant_id' => ['required', 'integer'],
        ]);

        $merchant  = Merchant::findOrFail($request->merchant_id);
        $resendKey = "email_resend:{$merchant->id}";
        $coolKey   = "email_resend_cool:{$merchant->id}";
        $resends   = Cache::get($resendKey, 0);

        if ($resends >= 3) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'RESEND_LIMIT',
                    'message' => 'Maximum 3 resends allowed. Please wait or contact support.',
                ],
            ], 429);
        }

        if (Cache::has($coolKey)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'COOLDOWN',
                    'message' => 'Please wait 60 seconds before requesting another OTP',
                ],
            ], 429);
        }

        $this->sendEmailOtp($merchant);

        Cache::put($resendKey, $resends + 1, now()->addHours(24));
        Cache::put($coolKey, 1, now()->addSeconds(60));

        return response()->json([
            'success' => true,
            'message' => 'OTP resent to ' . $merchant->email,
        ]);
    }

    // ─── Login ────────────────────────────────────────────────

    public function login(LoginRequest $request): JsonResponse
    {
        $lockKey     = "login_lock:{$request->email}";
        $attemptsKey = "login_attempts:{$request->email}";
        $attempts    = Cache::get($attemptsKey, 0);
        $maxAttempts = SystemSetting::get('login_lockout_attempts', 5);

        if (Cache::has($lockKey)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ACCOUNT_LOCKED',
                    'message' => 'Too many failed attempts. Please try again later.',
                ],
            ], 429);
        }

        $merchant = Merchant::where('email', $request->email)->first();

        if (!$merchant || !Hash::check($request->password, $merchant->password)) {
            $newAttempts = $attempts + 1;
            Cache::put($attemptsKey, $newAttempts, now()->addMinutes(30));

            if ($newAttempts >= $maxAttempts) {
                $lockoutMinutes = SystemSetting::get('login_lockout_minutes', 15);
                Cache::put($lockKey, 1, now()->addMinutes($lockoutMinutes));
            }

            MerchantLoginHistory::create([
                'merchant_id'    => $merchant?->id,
                'ip_address'     => $request->ip(),
                'user_agent'     => $request->userAgent(),
                'status'         => $newAttempts >= $maxAttempts ? 'blocked' : 'failed',
                'failure_reason' => 'Invalid credentials',
            ]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_CREDENTIALS',
                    'message' => 'Invalid email or password',
                ],
            ], 401);
        }

        if ($merchant->status === 'banned') {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'BANNED', 'message' => 'Account has been banned'],
            ], 403);
        }

        if ($merchant->status === 'suspended') {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'SUSPENDED',
                    'message' => 'Account suspended: ' . $merchant->suspension_reason,
                ],
            ], 403);
        }

        if (!$merchant->isEmailVerified()) {
            $this->sendEmailOtp($merchant);
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'EMAIL_NOT_VERIFIED',
                    'message' => 'Please verify your email. A new OTP has been sent.',
                ],
                'data' => ['merchant_id' => $merchant->id],
            ], 403);
        }

        Cache::forget($attemptsKey);
        Cache::forget($lockKey);

        if ($merchant->hasTwoFactor()) {
            $partialToken = Str::random(64);
            Cache::put("partial_auth:{$partialToken}", $merchant->id, now()->addMinutes(5));

            MerchantLoginHistory::create([
                'merchant_id' => $merchant->id,
                'ip_address'  => $request->ip(),
                'user_agent'  => $request->userAgent(),
                'status'      => 'success',
            ]);

            return response()->json([
                'success' => true,
                'data'    => [
                    'requires_2fa'  => true,
                    'partial_token' => $partialToken,
                ],
            ]);
        }

        Auth::guard('merchant')->login($merchant, $request->boolean('remember'));

        // Check for new IP
        $this->checkNewIpLogin($merchant, $request->ip(), $request->userAgent());

        $merchant->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        MerchantLoginHistory::create([
            'merchant_id' => $merchant->id,
            'ip_address'  => $request->ip(),
            'user_agent'  => $request->userAgent(),
            'status'      => 'success',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data'    => [
                'merchant'     => $this->merchantData($merchant),
                'requires_2fa' => false,
            ],
        ]);
    }

    // ─── Verify 2FA Login ─────────────────────────────────────

    public function verify2faLogin(Request $request): JsonResponse
    {
        $request->validate([
            'partial_token' => ['required', 'string'],
            'two_fa_code'   => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchantId = Cache::get("partial_auth:{$request->partial_token}");

        if (!$merchantId) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_TOKEN',
                    'message' => 'Session expired. Please login again.',
                ],
            ], 401);
        }

        $merchant = Merchant::findOrFail($merchantId);

        if ($this->twoFactorService->isLocked($merchant)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_LOCKED',
                    'message' => 'Too many failed 2FA attempts',
                ],
            ], 429);
        }

        if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        Cache::forget("partial_auth:{$request->partial_token}");
        Auth::guard('merchant')->login($merchant);

        // Check for new IP
        $this->checkNewIpLogin($merchant, $request->ip(), $request->userAgent());

        $merchant->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'data'    => ['merchant' => $this->merchantData($merchant)],
        ]);
    }

    // ─── Logout ───────────────────────────────────────────────

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('merchant')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully',
        ]);
    }

    // ─── Merchant Data Helper ─────────────────────────────────

    private function merchantData(Merchant $merchant): array
    {
        return [
            'id'             => $merchant->id,
            'uuid'           => $merchant->uuid,
            'account_type'   => $merchant->account_type,
            'business_name'  => $merchant->business_name,
            'email'          => $merchant->email,
            'phone'          => $merchant->phone,
            'email_verified' => $merchant->isEmailVerified(),
            'kyc_status'     => $merchant->isInr()
                ? ($merchant->kyc?->status ?? 'not_submitted')
                : null,
            'two_fa_enabled' => $merchant->hasTwoFactor(),
            'status'         => $merchant->status,
            'is_ready'       => $merchant->isReady(),
        ];
    }

    // ─── New IP Login Check ───────────────────────────────────

    /**
     * Check if login is from a new/unknown IP.
     * If new IP detected: send security alert, add to known IPs.
     */
    private function checkNewIpLogin(Merchant $merchant, string $ip, ?string $userAgent): void
    {
        $knownIps = $merchant->known_ips ?? [];

        if (empty($knownIps)) {
            // First login — store IP, no alert
            $merchant->update(['known_ips' => [$ip]]);
            return;
        }

        if (in_array($ip, $knownIps)) {
            // Known IP — no alert
            return;
        }

        // New IP detected — send alert
        $this->notificationService->sendNewIpLoginAlert(
            $merchant, $ip, $userAgent ?? 'Unknown'
        );

        // Add new IP to known list (keep last 20)
        $knownIps[] = $ip;
        $knownIps   = array_slice(array_unique($knownIps), -20);
        $merchant->update(['known_ips' => $knownIps]);
    }

    // ─── Request Password Reset ───────────────────────────────

    public function requestPasswordReset(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $merchant = Merchant::where('email', $request->email)->first();

        // Always return success (don't reveal if email exists)
        if (!$merchant) {
            return response()->json([
                'success' => true,
                'message' => 'If an account exists with this email, a reset link has been sent.',
            ]);
        }

        // Rate limit: 1 reset per 5 minutes
        $coolKey = "password_reset_cool:{$merchant->id}";
        if (Cache::has($coolKey)) {
            return response()->json([
                'success' => true,
                'message' => 'If an account exists with this email, a reset link has been sent.',
            ]);
        }

        // Generate token
        $token = Str::random(64);

        $merchant->update([
            'password_reset_token'      => hash('sha256', $token),
            'password_reset_expires_at' => now()->addHour(),
        ]);

        Cache::put($coolKey, 1, now()->addMinutes(5));

        // Send email
        $this->notificationService->sendPasswordResetEmail($merchant, $token);

        return response()->json([
            'success' => true,
            'message' => 'If an account exists with this email, a reset link has been sent.',
        ]);
    }

    // ─── Reset Password with Token ────────────────────────────

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token'                 => ['required', 'string', 'min:64'],
            'password'              => [
                'required', 'confirmed',
                \Illuminate\Validation\Rules\Password::min(8)
                    ->letters()->mixedCase()->numbers()->symbols(),
            ],
        ]);

        // Rate limit reset attempts per token
        $throttleKey = 'password_reset_attempt:' . hash('sha256', $request->token);
        $attempts    = \Illuminate\Support\Facades\Cache::get($throttleKey, 0);

        if ($attempts >= 5) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'TOO_MANY_ATTEMPTS',
                    'message' => 'Too many attempts. Please request a new reset link.',
                ],
            ], 429);
        }

        \Illuminate\Support\Facades\Cache::put($throttleKey, $attempts + 1, now()->addMinutes(15));

        $tokenHash = hash('sha256', $request->token);

        $merchant = Merchant::where('password_reset_token', $tokenHash)
            ->where('password_reset_expires_at', '>', now())
            ->first();

        if (!$merchant) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_TOKEN',
                    'message' => 'Reset link is invalid or has expired. Please request a new one.',
                ],
            ], 422);
        }

        $merchant->update([
            'password'                  => \Illuminate\Support\Facades\Hash::make($request->password),
            'password_reset_token'      => null,
            'password_reset_expires_at' => null,
        ]);

        // Notify merchant
        $this->notificationService->send(
            $merchant->id,
            'security_alert',
            "Your password has been successfully reset.\n\n" .
            "Time: " . now()->format('Y-m-d H:i:s') . " UTC\n" .
            "IP: " . request()->ip() . "\n\n" .
            "If you did not do this, contact support immediately."
        );

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully. Please login with your new password.',
        ]);
    }

    /**
     * GET /merchant/impersonate/{token}
     *
     * Consume impersonation token and login as merchant.
     * Called when admin opens the impersonation URL.
     *
     * - Verifies token exists in Redis
     * - Logs in as merchant
     * - Marks session as impersonated
     * - Deletes token (one-time use)
     * - Redirects to merchant dashboard
     */
    public function handleImpersonation(string $token): \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $cacheKey = "impersonate:{$token}";
        $data     = \Illuminate\Support\Facades\Cache::get($cacheKey);

        // Token not found or expired
        if (!$data) {
            if (request()->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'INVALID_TOKEN',
                        'message' => 'Impersonation token is invalid or has expired. Please generate a new one.',
                    ],
                ], 401);
            }

            // Redirect to a simple error page or merchant login
            return redirect()->route('merchant.login')
                ->with('error', 'Impersonation token expired. Please try again from admin panel.');
        }

        $merchantId = $data['merchant_id'];
        $adminId    = $data['admin_id'];
        $adminName  = $data['admin_name'];

        // Delete token immediately (one-time use)
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        // Find merchant
        $merchant = \App\Models\Merchant::find($merchantId);

        if (!$merchant) {
            if (request()->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => ['code' => 'MERCHANT_NOT_FOUND', 'message' => 'Merchant not found'],
                ], 404);
            }

            return redirect()->route('merchant.login')
                ->with('error', 'Merchant account not found.');
        }

        // Login as merchant
        \Illuminate\Support\Facades\Auth::guard('merchant')->login($merchant);

        // Mark session as impersonated
        session([
            'is_impersonated'          => true,
            'impersonated_by_admin'    => $adminId,
            'impersonated_admin_name'  => $adminName,
            'impersonation_started_at' => now()->toIso8601String(),
        ]);

        // Log impersonation login
        \App\Models\MerchantLoginHistory::create([
            'merchant_id'    => $merchant->id,
            'ip_address'     => request()->ip(),
            'user_agent'     => request()->userAgent(),
            'status'         => 'success',
            'failure_reason' => null,
            'country'        => null,
            'city'           => null,
        ]);

        \Illuminate\Support\Facades\Log::info("Admin impersonation login", [
            'admin_id'    => $adminId,
            'admin_name'  => $adminName,
            'merchant_id' => $merchant->id,
            'merchant'    => $merchant->business_name,
            'ip'          => request()->ip(),
        ]);

        // If API request: return JSON with session data
        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Logged in as {$merchant->business_name} (impersonated by admin)",
                'data'    => [
                    'merchant'        => $this->merchantData($merchant),
                    'is_impersonated' => true,
                    'admin_name'      => $adminName,
                ],
            ]);
        }

        // If browser request: redirect to merchant dashboard
        return redirect()->route('merchant.dashboard')
            ->with('info', "You are impersonating {$merchant->business_name}");
    }

    /**
     * GET /merchant/impersonation-status
     *
     * Check if current session is an impersonated session.
     * Frontend uses this to show "Impersonated by Admin" banner.
     */
    public function impersonationStatus(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'is_impersonated' => session('is_impersonated', false),
                'admin_name'      => session('impersonated_admin_name'),
                'started_at'      => session('impersonation_started_at'),
            ],
        ]);
    }
}