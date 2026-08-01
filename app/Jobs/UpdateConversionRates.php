<?php
// app/Jobs/UpdateConversionRates.php

namespace App\Jobs;

use App\Services\RateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class UpdateConversionRates implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 60;

    public function handle(RateService $rateService): void
    {
        $lock = Cache::lock('update_conversion_rates', 55);

        if (!$lock->get()) {
            Log::info("UpdateConversionRates: already running, skipping");
            return;
        }

        try {
            Log::info("UpdateConversionRates: fetching rates from all sources");
            $rate = $rateService->updateRates();
            Log::info("UpdateConversionRates: updated", [
                'mid_rate'  => $rate->mid_rate,
                'buy_rate'  => $rate->buy_rate,
                'sell_rate' => $rate->sell_rate,
            ]);
        } catch (\Exception $e) {
            Log::error("UpdateConversionRates failed: " . $e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("UpdateConversionRates job permanently failed: " . $exception->getMessage());

        // Alert admin — stale rates could cause financial issues
        app(\App\Services\NotificationService::class)->alertAdmin(
            "Exchange Rate Update Failed",
            "Failed to update USDT/INR exchange rates.\n\n" .
            "Error: {$exception->getMessage()}\n\n" .
            "Rates may be stale. Check API sources."
        );
    }

    public function backoff(): array
    {
        return [30, 60, 120];
    }
}