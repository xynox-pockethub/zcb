<?php

namespace Tests\Unit;

use App\Models\MerchantSettlementTiming;
use Carbon\Carbon;
use Tests\TestCase;

class SettlementTimingManualReleaseTest extends TestCase
{
    public function test_manual_timing_keeps_batch_in_future_until_operator_release(): void
    {
        $timing = new MerchantSettlementTiming([
            'timing_type' => 'manual',
            'daily_timezone' => 'UTC',
            'daily_cutoff_time' => '18:00',
            'weekly_day' => 1,
            'weekly_time' => '18:00',
        ]);

        $confirmedAt = Carbon::parse('2026-08-03 12:00:00');
        $batchWindow = $timing->calculateBatchWindow($confirmedAt);

        $this->assertSame('manual', $timing->timing_type);
        $this->assertTrue($batchWindow->greaterThan($confirmedAt->copy()->addYear()));
    }
}
