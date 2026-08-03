<?php

namespace Tests\Unit;

use App\Jobs\ProcessTatumWebhook;
use App\Models\ConversionDepositIntent;
use App\Models\TatumWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProcessTatumWebhookConversionRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_process_tatum_webhook_routes_to_conversion_intent()
    {
        $intent = ConversionDepositIntent::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'merchant_id' => null,
            'asset_key' => 'USDT:ERC20',
            'asset' => 'USDT',
            'chain' => 'ERC20',
            'decimals' => 6,
            'deposit_address' => '0xabc123',
            'status' => 'awaiting_payment',
            'expires_at' => now()->addMinutes(30),
        ]);

        $event = TatumWebhookEvent::create(['payload' => json_encode(['address' => '0xabc123'])]);

        // Mock ConversionDepositService
        $mockConversion = \Mockery::mock(\App\Services\ConversionDepositService::class);
        $mockConversion->shouldReceive('markConfirmed')->once()->withArgs(function ($i, $tx, $amount) use ($intent) {
            return $i->id === $intent->id;
        })->andReturn($intent);

        $this->app->instance(\App\Services\ConversionDepositService::class, $mockConversion);

        $payload = ['subscriptionType' => 'ADDRESS_EVENT', 'address' => '0xabc123', 'currency' => 'USDT', 'amount' => '1'];
        $job = new ProcessTatumWebhook($event->id, $payload);

        $job->handle($this->app->make(\App\Services\TatumService::class), $this->app->make(\App\Services\PaymentService::class), $this->app->make(\App\Services\ConversionDepositService::class));

        $event->refresh();
        $this->assertTrue($event->processed);
    }
}
