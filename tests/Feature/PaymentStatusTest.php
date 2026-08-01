<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Merchant;
use App\Models\PaymentOrder;
use Illuminate\Support\Str;

class PaymentStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_payment_status_returns_expected_shape()
    {
        // Create a merchant
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Test Merchant',
            'email' => 'merchant@example.test',
            'password' => bcrypt('secret'),
        ]);

        // Create a payment order
        $order = PaymentOrder::create([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchant->id,
            'service_type' => 'usdt_gateway',
            'merchant_order_id' => 'MO-1',
            'currency' => 'USDT',
            'chain' => 'TRC20',
            'requested_amount' => '1.000000',
            'gas_fee_usdt' => '0.010000',
            'total_pay_amount' => '1.010000',
            'platform_fee_percentage' => '0.0100',
            'platform_fee_amount' => '0.010000',
            'net_merchant_amount' => '1.000000',
            'status' => 'awaiting_payment',
            'expires_at' => now()->addDay(),
            'created_via' => 'api',
        ]);

        // Create an API key for the merchant with permission to read payments
        $apiKey = \App\Models\MerchantApiKey::create([
            'merchant_id' => $merchant->id,
            'label' => 'Test Key',
            'api_key' => 'test-api-key-1',
            'api_secret_encrypted' => encrypt('test-secret'),
            'api_secret_preview' => 'test-****',
            'can_create_payment' => true,
            'can_read_payment' => true,
            'can_read_balance' => true,
            'is_active' => true,
        ]);

        // Build signed headers (matching ApiAuthentication)
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $method = 'GET';
        $path = '/api/v1/payments/' . $order->uuid . '/status';
        $stringToSign = $timestamp . $nonce . $method . $path . '';
        $signature = hash_hmac('sha256', $stringToSign, 'test-secret');

        $server = [
            'HTTP_X_API_KEY' => $apiKey->api_key,
            'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_NONCE' => $nonce,
            'HTTP_X_SIGNATURE' => $signature,
        ];

        $response = $this->call('GET', '/api/v1/payments/' . $order->uuid . '/status', [], [], [], $server);

        $this->assertEquals(200, $response->getStatusCode(), 'Authenticated request should return 200: ' . $response->getContent());
        $responseData = json_decode($response->getContent(), true);
        $this->assertTrue($responseData['success']);
        $this->assertArrayHasKey('data', $responseData);
        $this->assertEquals('awaiting_payment', $responseData['data']['status']);
        $this->assertEquals('USDT', $responseData['data']['currency']);
        $this->assertEquals('TRC20', $responseData['data']['chain']);
        $this->assertEquals('1.000000', $responseData['data']['requested_amount']);

        // Also assert unauthorized when missing headers
        $unauthResp = $this->getJson('/api/v1/payments/' . $order->uuid . '/status');
        $unauthResp->assertStatus(401);
    }
}
