<?php

namespace Tests\Unit;

use App\Jobs\SweepConversionToTreasury;
use App\Jobs\PollConversionKmsAndConfirm;
use App\Models\ConversionDepositIntent;
use App\Models\HdDepositAddress;
use App\Models\HdWalletMasterKey;
use App\Models\MainWallet;
use App\Models\TreasuryWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class SweepConversionToTreasuryJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_sweep_conversion_to_treasury_dispatches_poller()
    {
        Bus::fake();

        // Setup entities
        $masterKey = HdWalletMasterKey::create(['chain' => 'ERC20', 'xpub' => 'xpub', 'tatum_signature_id' => 'sig', 'current_index' => 1, 'is_active' => true]);
        $mainWallet = MainWallet::create(['chain' => 'ERC20', 'label' => 'm', 'is_active' => true]);
        $hdAddress = HdDepositAddress::create(['merchant_id' => null, 'main_wallet_id' => $mainWallet->id, 'chain' => 'ERC20', 'address' => '0xfrom', 'hd_index' => 1, 'master_key_id' => $masterKey->id, 'status' => 'active']);

        $intent = ConversionDepositIntent::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'merchant_id' => null, 'asset_key' => 'USDT:ERC20', 'asset' => 'USDT', 'chain' => 'ERC20', 'decimals' => 6, 'received_amount' => '1', 'hd_address_id' => $hdAddress->id, 'status' => 'sweeping_to_treasury']);

        $treasury = TreasuryWallet::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'label' => 'treasury', 'chain' => 'ERC20', 'tatum_signature_id' => 'treasury-sig', 'cached_usdt_balance' => '1000', 'is_active' => true]);

        // Mock TatumService to return a kms ref
        $mockTatum = \Mockery::mock(\App\Services\TatumService::class);
        $mockTatum->shouldReceive('estimateEvmTokenFee')->andReturn(['gasLimit' => 65000, 'gasPrice' => '5']);
        $mockTatum->shouldReceive('sendUsdt')->once()->andReturn('kms-123');
        $this->app->instance(\App\Services\TatumService::class, $mockTatum);

        // Mock resolver to return treasury
        $mockResolver = \Mockery::mock(\App\Services\ConversionTreasurySweepService::class);
        $mockResolver->shouldReceive('resolveDestination')->andReturn($treasury);
        $this->app->instance(\App\Services\ConversionTreasurySweepService::class, $mockResolver);

        $job = new SweepConversionToTreasury($intent->id);
        $job->handle($this->app->make(\App\Services\TatumService::class), $this->app->make(\App\Services\ConversionTreasurySweepService::class), $this->app->make(\App\Services\WalletService::class));

        Bus::assertDispatched(PollConversionKmsAndConfirm::class, function ($job) use ($intent) {
            return $job->intentId === $intent->id;
        });
    }
}
