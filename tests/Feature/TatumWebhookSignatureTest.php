<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TatumWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_signature_is_rejected_with_403()
    {
        // Ensure a webhook secret is configured so verification runs
        $this->app['config']->set('services.tatum.webhook_hmac_secret', 'test-secret');

        $payload = [
            'subscriptionType' => 'ADDRESS_EVENT',
            'chain' => 'TRON',
            'address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'txId' => '0xdeadbeef',
            'amount' => '1.000000',
        ];

        $raw = json_encode($payload);

        // Provide an invalid signature
        $headers = [
            'X-Payload-Hash' => 'invalidsignature',
            'CONTENT_TYPE' => 'application/json',
        ];

        $response = $this->postJson('/api/webhooks/tatum', $payload, $headers);

        $response->assertStatus(403)
                 ->assertJson(['success' => false, 'error' => ['code' => 'INVALID_SIGNATURE']]);
    }
}
