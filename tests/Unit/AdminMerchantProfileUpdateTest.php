<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\MerchantController;
use App\Models\Merchant;
use App\Services\NotificationService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AdminMerchantProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_update_top_level_merchant_profile_fields(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Original Merchant',
            'email' => 'merchant@example.com',
            'phone' => '9999999999',
            'password' => bcrypt('secret'),
            'country' => 'India',
            'timezone' => 'Asia/Kolkata',
            'status' => 'active',
            'fee_inr_in_inr_out' => '2.0000',
            'fee_usdt_in_usdt_out' => '1.0000',
            'webhook_url' => 'https://example.test/webhook',
            'webhook_secret' => 'old-secret',
        ]);

        $admin = new class {
            public int $id = 7;
            public function log(string $event, array $payload = []): void {}
        };

        $request = Request::create('/admin/merchants/' . $merchant->id, 'PATCH', [
            'business_name' => 'Updated Merchant',
            'country' => 'United Arab Emirates',
            'timezone' => 'Asia/Dubai',
            'fee_usdt_in_usdt_out' => '1.2500',
            'webhook_url' => 'https://example.test/new-webhook',
        ]);
        $request->attributes->set('admin', $admin);

        $controller = new MerchantController(
            app(WalletService::class),
            Mockery::mock(NotificationService::class)
        );

        $response = $controller->updateMerchant($request, $merchant->id);
        $payload = json_decode($response->getContent(), true);

        $merchant->refresh();

        $this->assertTrue($payload['success']);
        $this->assertSame('Updated Merchant', $merchant->business_name);
        $this->assertSame('United Arab Emirates', $merchant->country);
        $this->assertSame('Asia/Dubai', $merchant->timezone);
        $this->assertSame('1.2500', (string) $merchant->fee_usdt_in_usdt_out);
        $this->assertSame('https://example.test/new-webhook', $merchant->webhook_url);
    }
}
