<?php
// app/Http/Middleware/ApiAuthentication.php

namespace App\Http\Middleware;

use App\Models\MerchantApiKey;
use App\Models\Merchant;
use App\Models\ApiRequestLog;
use App\Models\SystemSetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class ApiAuthentication
{
    public function handle(Request $request, Closure $next): mixed
    {
        $startTime = microtime(true);

        $apiKey    = $request->header('X-API-Key');
        $timestamp = $request->header('X-Timestamp');
        $nonce     = $request->header('X-Nonce');
        $signature = $request->header('X-Signature');

        // ── All headers required ──────────────────────────────
        if (!$apiKey || !$timestamp || !$nonce || !$signature) {
            return $this->unauthorized(
                'Missing required headers: X-API-Key, X-Timestamp, X-Nonce, X-Signature'
            );
        }

        // ── Timestamp window check (fast fail — no DB hit) ────
        $tolerance = SystemSetting::get('api_timestamp_tolerance_seconds', 300);
        $now       = time();

        if (abs($now - (int) $timestamp) > $tolerance) {
            return $this->unauthorized(
                'Request expired. Check your system clock. ' .
                "Tolerance: {$tolerance} seconds"
            );
        }

        // ── Nonce format validation ───────────────────────────
        if (strlen($nonce) < 8 || strlen($nonce) > 128) {
            return $this->unauthorized('Invalid nonce format (8-128 chars required)');
        }

        // ── Find API key ──────────────────────────────────────
        $apiKeyModel = MerchantApiKey::where('api_key', $apiKey)
            ->where('is_active', true)
            ->first();

        if (!$apiKeyModel) {
            $this->logRequest($request, null, null, 401, $startTime);
            return $this->unauthorized('Invalid API key');
        }

        if ($apiKeyModel->isExpired()) {
            $this->logRequest($request, null, $apiKeyModel->id, 401, $startTime);
            return $this->unauthorized('API key has expired');
        }

        // ── Load merchant ─────────────────────────────────────
        $merchant = Merchant::find($apiKeyModel->merchant_id);

        if (!$merchant || $merchant->status !== 'active') {
            $this->logRequest($request, $merchant?->id, $apiKeyModel->id, 403, $startTime);
            return $this->forbidden('Merchant account is not active');
        }

        // ── HMAC signature verification ───────────────────────
        // FIX 1: Include $apiKey in stringToSign to prevent
        //         cross-key signature replay attacks.
        // FIX 2: Verify signature BEFORE consuming nonce.
        $rawBody      = $request->getContent();
        $path         = '/' . $request->path();
        $method       = strtoupper($request->method());
        $stringToSign = $apiKey . $timestamp . $nonce . $method . $path . $rawBody;

        try {
            $apiSecret   = $apiKeyModel->getDecryptedSecret();
            $expectedSig = hash_hmac('sha256', $stringToSign, $apiSecret);
        } catch (\Exception $e) {
            Log::error('API key secret decryption failed', [
                'api_key_id' => $apiKeyModel->id,
                'error'      => $e->getMessage(),
            ]);
            return $this->unauthorized('API key configuration error');
        }

        if (!hash_equals($expectedSig, $signature)) {
            $this->logRequest($request, $merchant->id, $apiKeyModel->id, 401, $startTime);
            return $this->unauthorized('Invalid signature');
        }

        // ── Nonce uniqueness check (AFTER signature verified) ─
        // FIX: Moved nonce consumption AFTER signature check.
        //      Cache::add is atomic on Redis (SET NX).
        //      If Redis is down we FAIL CLOSED.
        $nonceKey = "nonce:{$apiKey}:{$nonce}";
        $nonceTtl = $tolerance + 60;

        try {
            $added = Cache::add($nonceKey, now()->timestamp, $nonceTtl);
            if (!$added) {
                $this->logRequest($request, $merchant->id, $apiKeyModel->id, 401, $startTime);
                return $this->unauthorized('Duplicate request detected — nonce already used');
            }
        } catch (\Exception $e) {
            // FIX: Redis down → fail closed, never silently bypass
            Log::critical('Cache unavailable for nonce check — blocking request', [
                'api_key' => substr($apiKey, 0, 8) . '...',
                'error'   => $e->getMessage(),
            ]);
            return $this->unauthorized('Service temporarily unavailable — please retry');
        }

        // ── Rate limiting ─────────────────────────────────────
        $rateLimit = SystemSetting::get('api_rate_limit_per_minute', 100);
        $rateKey   = "api_rate:{$apiKey}";

        if (RateLimiter::tooManyAttempts($rateKey, $rateLimit)) {
            $this->logRequest($request, $merchant->id, $apiKeyModel->id, 429, $startTime, true);
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'RATE_LIMIT_EXCEEDED',
                    'message' => "Rate limit of {$rateLimit} requests/minute exceeded",
                ],
            ], 429);
        }

        RateLimiter::hit($rateKey, 60);

        // ── IP whitelist ──────────────────────────────────────
        if (!$apiKeyModel->isIpAllowed($request->ip())) {
            $this->logRequest($request, $merchant->id, $apiKeyModel->id, 403, $startTime);
            return $this->forbidden('IP address not in whitelist');
        }

        // ── Mark key used ─────────────────────────────────────
        $apiKeyModel->markUsed($request->ip());

        // ── Attach to request ─────────────────────────────────
        $request->attributes->set('merchant', $merchant);
        $request->attributes->set('api_key', $apiKeyModel);

        $response = $next($request);

        $this->logRequest(
            $request,
            $merchant->id,
            $apiKeyModel->id,
            $response->getStatusCode(),
            $startTime
        );

        return $response;
    }

    private function unauthorized(string $message): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => ['code' => 'UNAUTHORIZED', 'message' => $message],
        ], 401);
    }

    private function forbidden(string $message): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => ['code' => 'FORBIDDEN', 'message' => $message],
        ], 403);
    }

    private function logRequest(
        Request $request,
        ?int    $merchantId,
        ?int    $apiKeyId,
        int     $statusCode,
        float   $startTime,
        bool    $isRateLimited = false
    ): void {
        try {
            ApiRequestLog::create([
                'merchant_id'     => $merchantId,
                'api_key_id'      => $apiKeyId,
                'ip_address'      => $request->ip(),
                'endpoint'        => '/' . $request->path(),
                'method'          => $request->method(),
                'request_body'    => $this->sanitizeBody($request->all()),
                'response_status' => $statusCode,
                'duration_ms'     => (int) ((microtime(true) - $startTime) * 1000),
                'is_rate_limited' => $isRateLimited,
            ]);
        } catch (\Exception $e) {
            Log::warning('Failed to log API request: ' . $e->getMessage());
        }
    }

    private function sanitizeBody(array $body): array
    {
        $sanitized = \App\Support\LogSanitizer::sanitize($body);
        if (!is_array($sanitized)) {
            return ['value' => (string) $sanitized];
        }
        return $sanitized;
    }
}