<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversionIntegrationSkeletonTest extends TestCase
{
    use RefreshDatabase;

    public function test_end_to_end_conversion_flow_skeleton()
    {
        if (empty(config('services.tatum.api_key'))) {
            $this->markTestSkipped('Tatum sandbox credentials not configured');
        }

        // This skeleton outlines the steps for a full E2E test.
        // 1) Create a merchant and conversion intent via API
        // 2) Call WalletService::allocateHdAddressForConversion (already executed in controller)
        // 3) Simulate Tatum webhook for incoming deposit (POST to webhook endpoint)
        // 4) Assert ProcessTatumWebhook job is queued/processed and SweepConversionToTreasury is dispatched
        // 5) Mock KMS to return tx id and poller to confirm -> intent becomes ready_to_convert
        // 6) Assert CompleteConversionFromIntent is dispatched and conversion completes

        $this->assertTrue(true, 'Integration skeleton — enable by providing Tatum sandbox credentials and implementing test fixtures');
    }
}
