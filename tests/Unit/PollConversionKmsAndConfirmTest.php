<?php

namespace Tests\Unit;

use App\Jobs\PollConversionKmsAndConfirm;
use App\Models\BlockchainTransaction;
use App\Models\ConversionDepositIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PollConversionKmsAndConfirmTest extends TestCase
{
    use RefreshDatabase;

    public function test_poller_marks_treasury_sweep_confirmed_when_confirmations_reached()
    {
        // Create intent
        $intent = ConversionDepositIntent::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'merchant_id' => null, 'asset_key' => 'USDT:ERC20', 'asset' => 'USDT', 'chain' => 'ERC20', 'decimals' => 6, 'received_amount' => '1', 'status' => 'sweeping_to_treasury']);

        // Create placeholder blockchain tx
        $btx = BlockchainTransaction::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'conversion_id' => null, 'tx_type' => 'sweep_hd_to_treasury', 'chain' => 'ERC20', 'token' => 'USDT', 'from_address' => '0xfrom', 'to_address' => '0xto', 'amount' => '1', 'kms_tx_ref' => 'kms-123', 'status' => 'broadcasting']);

        // Mock TatumService to return tx id and then return block
        $mockTatum = \Mockery::mock(\App\Services\TatumService::class);
        $mockTatum->shouldReceive('getKmsTransactionStatus')->with('kms-123')->andReturn(['tx_id' => '0xabc', 'completed' => true]);
        $mockTatum->shouldReceive('getTransactionBlock')->with('ERC20', '0xabc')->andReturn(100);
        $this->app->instance(\App\Services\TatumService::class, $mockTatum);

        // Mock WalletService confirmations
        $mockWallet = \Mockery::mock(\App\Services\WalletService::class);
        $mockWallet->shouldReceive('getRequiredConfirmations')->andReturn(1);
        $mockWallet->shouldReceive('getConfirmations')->andReturn(1);
        $this->app->instance(\App\Services\WalletService::class, $mockWallet);

        // Mock resolver to expect markTreasurySweepConfirmed
        $mockResolver = \Mockery::mock(\App\Services\ConversionTreasurySweepService::class);
        $mockResolver->shouldReceive('markTreasurySweepConfirmed')->once()->withArgs(function ($i, $txHash) use ($intent) {
            return $i->id === $intent->id && $txHash === '0xabc';
        })->andReturn($intent);
        $this->app->instance(\App\Services\ConversionTreasurySweepService::class, $mockResolver);

        $job = new PollConversionKmsAndConfirm('kms-123', $intent->id, 'ERC20', 1, 1);
        $job->handle($this->app->make(\App\Services\TatumService::class), $this->app->make(\App\Services\WalletService::class), $this->app->make(\App\Services\ConversionTreasurySweepService::class));

        $intent->refresh();
        $this->assertEquals('ready_to_convert', $intent->status);
    }
}
