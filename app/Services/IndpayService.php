<?php

namespace App\Services;

use App\Support\LogSanitizer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Private adapter for Indpay. Never return provider payloads or credentials to merchants.
 */
class IndpayService
{
    private function client(): PendingRequest
    {
        return Http::asMultipart()
            ->acceptJson()
            ->connectTimeout((int) config('services.indpay.connect_timeout', 10))
            ->timeout((int) config('services.indpay.timeout', 30));
    }

    private function credentials(): array
    {
        $required = ['user_token', 'api_password', 'merchant_id'];
        $values = [
            'user_token' => config('services.indpay.user_token'),
            'api_password' => config('services.indpay.api_password'),
            'api_merchant_id' => config('services.indpay.merchant_id'),
        ];
        foreach ($required as $key) {
            $value = $key === 'merchant_id' ? $values['api_merchant_id'] : $values[$key];
            if (blank($value)) {
                throw new \RuntimeException('Indpay is not configured: missing ' . $key);
            }
        }
        return $values;
    }

    public function createDeepLink(array $payment): array
    {
        $payload = array_merge($this->credentials(), [
            'order_id' => $payment['order_id'],
            'amount' => $payment['amount'],
            'name' => $payment['name'],
            'email' => $payment['email'],
            'mobile' => $payment['mobile'],
            'redirect_url' => $payment['redirect_url'],
        ]);

        return $this->post(config('services.indpay.payin_intent_url'), $payload, 'payin intent');
    }

    public function payinStatus(string $orderId, string $amount): array
    {
        return $this->post(config('services.indpay.payin_status_url'), array_merge($this->credentials(), [
            'order_id' => $orderId,
            'amount' => $amount,
            // Provider docs have conflicting merchant-key names. Set only when supplied.
            'merchant_secret_key' => config('services.indpay.merchant_secret_key'),
        ]), 'payin status');
    }

    public function balance(): array
    {
        return $this->post(config('services.indpay.balance_url'), $this->credentials(), 'balance');
    }

    public function createPayout(array $payout): array
    {
        $pin = config('services.indpay.transaction_pin');
        $walletId = config('services.indpay.wallet_id');
        if (blank($pin) || blank($walletId)) {
            throw new \RuntimeException('Indpay payout is not configured');
        }
        return $this->post(config('services.indpay.payout_url'), array_merge($this->credentials(), [
            'merchant_secret_key' => config('services.indpay.merchant_secret_key'),
            'transaction_pin' => $pin,
            'wallet_id' => $walletId,
            ...$payout,
        ]), 'payout');
    }

    public function payoutStatus(string $orderId): array
    {
        $walletId = config('services.indpay.wallet_id');
        if (blank($walletId)) throw new \RuntimeException('Indpay wallet id is not configured');
        return $this->post(config('services.indpay.payout_status_url'), array_merge($this->credentials(), [
            'wallet_id' => $walletId, 'order_id' => $orderId,
        ]), 'payout status');
    }

    private function post(?string $url, array $payload, string $operation): array
    {
        if (blank($url)) {
            throw new \RuntimeException("Indpay {$operation} URL is not configured");
        }
        $payload = array_filter($payload, fn ($value) => $value !== null && $value !== '');
        $response = $this->client()->post($url, $payload);
        $body = $response->json();
        if (!is_array($body)) {
            throw new \RuntimeException("Indpay {$operation} returned a non-JSON response (HTTP {$response->status()})");
        }
        if (!$response->successful()) {
            Log::warning("Indpay {$operation} HTTP failure", LogSanitizer::sanitize([
                'http_status' => $response->status(), 'response' => $body,
            ]));
            throw new \RuntimeException("Indpay {$operation} request failed");
        }
        return $body;
    }
}
