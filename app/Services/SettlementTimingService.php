<?php

namespace App\Services;

use App\Models\MerchantSettlementTiming;
use App\Models\SettlementTimingDefault;
use Carbon\Carbon;

class SettlementTimingService
{
    public function calculateBatchWindow(int $merchantId, string $currency, Carbon $confirmedAt): Carbon
    {
        $timing = MerchantSettlementTiming::where('merchant_id', $merchantId)
            ->where('currency', $currency)
            ->first();

        if ($timing && $timing->use_custom_timing) {
            return $timing->calculateBatchWindow($confirmedAt);
        }

        $default = SettlementTimingDefault::getFor($currency);

        return match ($default->timing_type) {
            'instant' => $confirmedAt->copy(),
            'hourly' => $confirmedAt->copy()->startOfHour()->addHour(),
            'daily' => $confirmedAt->copy()
                ->setTimezone($default->daily_timezone)
                ->setTimeFromTimeString($default->daily_cutoff_time)
                ->addDay()
                ->setTimezone('UTC'),
            'weekly' => $confirmedAt->copy()
                ->next($default->weekly_day)
                ->setTimeFromTimeString($default->weekly_time)
                ->setTimezone('UTC'),
            'manual' => $confirmedAt->copy()->addYears(100),
            default => $confirmedAt->copy()->startOfHour()->addHour(),
        };
    }

    public function getTimingType(int $merchantId, string $currency): string
    {
        $timing = MerchantSettlementTiming::where('merchant_id', $merchantId)
            ->where('currency', $currency)
            ->first();

        if ($timing && $timing->use_custom_timing) {
            return $timing->timing_type;
        }

        return SettlementTimingDefault::getFor($currency)->timing_type;
    }

    public function getTimingConfig(int $merchantId, string $currency): array
    {
        $timing = MerchantSettlementTiming::where('merchant_id', $merchantId)
            ->where('currency', $currency)
            ->first();

        if ($timing && $timing->use_custom_timing) {
            return $timing->toArray();
        }

        return SettlementTimingDefault::getFor($currency)->toArray();
    }
}
