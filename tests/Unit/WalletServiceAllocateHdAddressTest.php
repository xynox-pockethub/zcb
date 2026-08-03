<?php

namespace Tests\Unit;

use App\Models\HdWalletMasterKey;
use App\Models\HdDepositAddress;
use App\Models\MainWallet;
use App\Models\Merchant;
use App\Models\ConversionDepositIntent;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletServiceAllocateHdAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_allocate_hd_address_for_conversion_attaches_address_to_intent()
    {
        // Prepare DB fixtures
        $merchant = Merchant::factory()->create();

        // Ensure a master key exists for chain
        $masterKey = HdWalletMasterKey::create([
            'chain' => 'ERC20',
            'xpub' => 'xpub-test',
            'tatum_signature_id' => 'sig-test',
            'current_index' => 1,
            'is_active' => true,
        ]);

        $mainWallet = MainWallet::create(['chain' => 'ERC20', 'label' => 'main-1', 'is_active' => true]);

        $intent = ConversionDepositIntent::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'merchant_id' => $merchant->id,
            'asset_key' => 'USDT:ERC20',
            'asset' => 'USDT',
            'chain' => 'ERC20',
            'decimals' => 6,
            'status' => 'created',
            'expires_at' => now()->addMinutes(30),
        ]);

        // Mock TatumService
        $mockTatum = \Mockery::mock(\App\Services\TatumService::class);
        $mockTatum->shouldReceive('deriveAddress')->once()->andReturn('0xdeadbeef');
        $mockTatum->shouldReceive('subscribeToAddress')->once()->andReturn('sub-abc');

        $this->app->instance(\App\Services\TatumService::class, $mockTatum);

        $walletService = $this->app->make(WalletService::class);

        $hdAddress = $walletService->allocateHdAddressForConversion($intent);

        $this->assertInstanceOf(HdDepositAddress::class, $hdAddress);
        $this->assertEquals('0xdeadbeef', $hdAddress->address);

        $intent->refresh();
        $this->assertEquals('0xdeadbeef', $intent->deposit_address);
        $this->assertEquals($hdAddress->id, $intent->hd_address_id);
        $this->assertEquals('awaiting_payment', $intent->status);
    }
}
