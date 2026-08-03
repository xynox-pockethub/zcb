<?php

namespace Tests\Unit;

use App\Models\ConversionDepositIntent;
use App\Services\ExchangeService;
use Tests\TestCase;

class CompleteConversionFromIntentTest extends TestCase
{
    public function test_complete_conversion_from_intent_requires_ready_state()
    {
        // This is a smoke/unit test asserting the guard behavior.
        // More detailed integration tests require DB fixtures and Tatum sandbox.
        $this->expectException(\LogicException::class);

        $intent = new ConversionDepositIntent();
        $intent->status = 'sweeping_to_treasury';

        $exchange = $this->app->make(ExchangeService::class);

        $exchange->completeConversionFromIntent($intent);
    }
}
