<?php
// app/Jobs/CompleteConversionFromIntent.php

namespace App\Jobs;

use App\Models\ConversionDepositIntent;
use App\Services\ExchangeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CompleteConversionFromIntent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 300;

    public function __construct(public readonly int $intentId) {}

    public function handle(ExchangeService $exchangeService): void
    {
        $intent = ConversionDepositIntent::find($this->intentId);
        if (!$intent) {
            Log::warning('CompleteConversionFromIntent: intent not found', ['intent_id' => $this->intentId]);
            return;
        }

        try {
            $exchangeService->completeConversionFromIntent($intent);
            Log::info('CompleteConversionFromIntent: conversion completed', ['intent_id' => $this->intentId]);
        } catch (\Throwable $e) {
            Log::error('CompleteConversionFromIntent job failed', ['intent_id' => $this->intentId, 'error' => $e->getMessage()]);
            // Mark intent for manual review to avoid losing funds
            try {
                $intent->update(['status' => 'manual_review', 'failure_reason' => 'Conversion completion failed: ' . $e->getMessage()]);
            } catch (\Throwable $inner) {
                Log::error('Failed to mark intent manual_review', ['intent_id' => $this->intentId, 'error' => $inner->getMessage()]);
            }
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('CompleteConversionFromIntent job permanently failed', ['intent_id' => $this->intentId, 'error' => $exception->getMessage()]);
        ConversionDepositIntent::whereKey($this->intentId)->update(['status' => 'manual_review', 'failure_reason' => 'Job fatal error']);
    }
}
