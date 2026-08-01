<?php

namespace Tests\Feature;

use App\Jobs\ProcessTatumWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TatumWebhookDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_webhook_dispatches_processing_job(): void
    {
        $this->app['config']->set('services.tatum.webhook_hmac_secret', 'test-secret');

        Queue::fake();

        $payload = [
            'subscriptionType' => 'ADDRESS_EVENT',
            'chain' => 'TRON',
            'address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'txId' => '0xfeedface',
            'amount' => '1.000000',
            'currency' => 'USDT',
        ];

        $raw = json_encode($payload);
        $signature = hash_hmac('sha256', $raw, 'test-secret');

        $response = $this->postJson('/api/webhooks/tatum', $payload, [
            'X-Payload-Hash' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ]);

        $response->assertStatus(200);

        Queue::assertPushed(ProcessTatumWebhook::class, function (ProcessTatumWebhook $job) use ($payload): bool {
            return $job->payload['txId'] === $payload['txId'] && $job->payload['address'] === $payload['address'];
        });
    }
}
