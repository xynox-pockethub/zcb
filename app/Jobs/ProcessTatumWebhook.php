<?php
// app/Jobs/ProcessTatumWebhook.php

namespace App\Jobs;

use App\Models\PaymentOrder;
use App\Models\TatumWebhookEvent;
use App\Services\MoneyService;
use App\Services\PaymentService;
use App\Services\TatumService;
use App\Support\LogSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessTatumWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 120;

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function __construct(
        public readonly int   $eventId,
        public readonly array $payload,
    ) {}

    public function handle(TatumService $tatumService, PaymentService $paymentService, \App\Services\ConversionDepositService $conversionDepositService): void
    {
        $event = TatumWebhookEvent::find($this->eventId);

        if (!$event) {
            Log::warning('ProcessTatumWebhook: event not found', [
                'event_id' => $this->eventId,
            ]);
            return;
        }

        // Idempotency: skip already processed
        if ($event->processed) {
            Log::info('ProcessTatumWebhook: event already processed', [
                'event_id' => $this->eventId,
            ]);
            return;
        }

        $eventType = $this->payload['subscriptionType'] ?? '';
        $address   = $this->payload['address'] ?? null;

        // ── Handle both ADDRESS_EVENT (USDT) and ADDRESS_TRANSACTION (native) ──
        if (!in_array($eventType, ['ADDRESS_EVENT', 'ADDRESS_TRANSACTION', 'INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'])) {
            Log::info('ProcessTatumWebhook: unhandled event type', LogSanitizer::sanitize([
                'event_id'   => $event->id,
                'event_type' => $eventType,
            ]));
            $event->markProcessed();
            return;
        }

        if (!$address) {
            $event->update(['processing_error' => 'No address in payload']);
            $event->markProcessed();
            return;
        }

        // ── Detect currency from payload ──────────────────────
        $currency = $this->detectCurrency($this->payload, $eventType);

        if (!$currency) {
            Log::info('ProcessTatumWebhook: could not detect currency, skipping',
                LogSanitizer::sanitize([
                    'event_id'   => $event->id,
                    'event_type' => $eventType,
                    'payload'    => array_keys($this->payload),
                ])
            );
            $event->markProcessed();
            return;
        }

        $isNative = TatumService::isNativeCoin($currency);

        // ── Get correct decimals for currency ─────────────────
        $decimals = $this->getDecimalsForCurrency($currency, $this->payload['chain'] ?? '');

        // ── Extract amount ────────────────────────────────────
        $receivedAmount = $this->extractAmount($this->payload, $currency, $decimals, $tatumService);

        if (MoneyService::compare($receivedAmount, '0', $decimals) <= 0) {
            Log::info('ProcessTatumWebhook: zero amount, skipping', LogSanitizer::sanitize([
                'event_id' => $event->id,
                'currency' => $currency,
                'amount'   => $receivedAmount,
            ]));
            $event->markProcessed();
            return;
        }

        $txHash      = $this->payload['txId'] ?? null;
        $blockNumber = (int) ($this->payload['blockNumber'] ?? 0);

        // ── Conversion deposit intent routing (take precedence) ──
        $conversionIntent = \App\Models\ConversionDepositIntent::where('deposit_address', $address)
            ->whereIn('status', ['created', 'awaiting_payment', 'detecting', 'confirming', 'sweeping_to_treasury'])
            ->first();

        if ($conversionIntent) {
            Log::info('ProcessTatumWebhook: conversion deposit event detected', [
                'event_id' => $event->id,
                'intent_id' => $conversionIntent->uuid,
                'address' => $address,
                'tx_hash' => $txHash,
                'amount' => $receivedAmount,
            ]);

            // Notify conversion service of detection/confirmation
            $conversionDepositService->markConfirmed($conversionIntent, $txHash ?? '', $receivedAmount);

            $event->markProcessed();
            return;
        }

        // ── Find payment order ────────────────────────────────
        // Look for order matching address AND currency
        $order = PaymentOrder::where('deposit_address', $address)
            ->where('currency', $currency)
            ->whereIn('status', [
                'awaiting_payment',
                'detecting',
                'confirming',
                'partial',
            ])
            ->first();

        if (!$order) {
            // Check expired orders (late payment)
            $expiredOrder = PaymentOrder::where('deposit_address', $address)
                ->where('currency', $currency)
                ->where('status', 'expired')
                ->first();

            if ($expiredOrder) {
                Log::info('ProcessTatumWebhook: late payment detected',
                    LogSanitizer::sanitize([
                        'event_id' => $event->id,
                        'order_id' => $expiredOrder->uuid,
                        'currency' => $currency,
                        'tx_hash'  => $txHash,
                        'amount'   => $receivedAmount,
                    ])
                );
                $paymentService->handleLatePayment(
                    $expiredOrder, $txHash ?? '', $receivedAmount
                );
            } else {
                // Could be USDT on a native coin address or vice versa
                // Try without currency filter as fallback
                $anyOrder = PaymentOrder::where('deposit_address', $address)
                    ->whereIn('status', ['awaiting_payment', 'detecting', 'confirming', 'partial'])
                    ->first();

                if ($anyOrder && $anyOrder->currency !== $currency) {
                    Log::info('ProcessTatumWebhook: currency mismatch on address', LogSanitizer::sanitize([
                        'event_id'        => $event->id,
                        'event_currency'  => $currency,
                        'order_currency'  => $anyOrder->currency,
                        'address'         => $address,
                    ]));
                } else {
                    Log::warning('ProcessTatumWebhook: no order found for address',
                        LogSanitizer::sanitize([
                            'event_id' => $event->id,
                            'currency' => $currency,
                            'tx_hash'  => $txHash,
                        ])
                    );
                }
            }

            $event->markProcessed();
            return;
        }

        if ($order->isExpired()) {
            $paymentService->handleLatePayment(
                $order, $txHash ?? '', $receivedAmount
            );
            $event->markProcessed();
            return;
        }

        $paymentService->handlePaymentDetected(
            $order, $txHash ?? '', $receivedAmount, $blockNumber
        );

        $event->markProcessed();
    }

    // ─── Detect Currency from Payload ────────────────────────

    /**
     * Detect what currency was received in this webhook.
     *
     * For ADDRESS_EVENT (token transfers):
     *   - payload['currency'] = 'USDT', 'USDC' etc
     *
     * For ADDRESS_TRANSACTION (native transfers):
     *   - payload['currency'] = chain native (BNB, TRX, ETH)
     *   - OR derive from chain field
     *
     * Returns null if currency is not supported.
     */
    private function detectCurrency(array $payload, string $eventType): ?string
    {
        $rawCurrency = strtoupper($payload['currency'] ?? '');
        $chain       = strtoupper($payload['chain'] ?? '');

        // FIX: Extended currency normalisation map
        $currencyNormaliseMap = [
            'USDT'     => 'USDT',
            'BNB'      => 'BNB',
            'TRX'      => 'TRX',
            'ETH'      => 'ETH',
            'TRON'     => 'TRX',
            'BSC'      => 'BNB',
            'ETHEREUM' => 'ETH',
            'BNBMAINNET' => 'BNB',
        ];

        // Direct or normalised currency field
        if (isset($currencyNormaliseMap[$rawCurrency])) {
            return $currencyNormaliseMap[$rawCurrency];
        }

        // ADDRESS_TRANSACTION: derive from chain field
        // (Tatum may not send currency for native transfers)
        if (in_array($eventType, ['ADDRESS_TRANSACTION', 'INCOMING_NATIVE_TX'], true)) {
            $nativeFromChain = match ($chain) {
                'TRON', 'TRX', 'TRON-MAINNET'     => 'TRX',
                'BSC', 'BNB', 'BSC-MAINNET'        => 'BNB',
                'ETH', 'ETHEREUM', 'ETH-MAINNET'   => 'ETH',
                default                             => null,
            };

            if ($nativeFromChain) {
                return $nativeFromChain;
            }

            // FIX: Try subscription_id lookup as last resort
            // If we subscribed with ADDRESS_TRANSACTION we know it's native
            // Try to find the payment order's chain via the address
            $address = $payload['address'] ?? null;
            if ($address) {
                $order = \App\Models\PaymentOrder::where('deposit_address', $address)
                    ->whereNotNull('chain')
                    ->value('chain');

                if ($order) {
                    return match ($order) {
                        'TRC20' => 'TRX',
                        'BEP20' => 'BNB',
                        'ERC20' => 'ETH',
                        default => null,
                    };
                }
            }
        }

        return null;
    }

    // ─── Get Decimals for Currency ────────────────────────────

    private function getDecimalsForCurrency(string $currency, string $chain): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> $this->getUsdtDecimalsForChain($chain),
            default      => 6,
        };
    }

    private function getUsdtDecimalsForChain(string $chain): int
    {
        return match (strtoupper($chain)) {
            'BSC', 'BNB', 'BEP20' => 18, // BEP20 USDT has 18 decimals
            default                => 6,  // TRC20/ERC20 USDT has 6 decimals
        };
    }

    // ─── Extract Amount from Payload ─────────────────────────

    /**
     * Extract the received amount from webhook payload.
     *
     * For ADDRESS_EVENT: payload['amount'] is usually in token units
     * For ADDRESS_TRANSACTION (native): payload['amount'] may be in
     *   smallest unit (wei/sun) OR in readable units depending on Tatum version.
     *
     * We handle both cases safely.
     */
    private function extractAmount(
        array       $payload,
        string      $currency,
        int         $decimals,
        TatumService $tatumService
    ): string {
        $rawAmount = $payload['amount'] ?? $payload['value'] ?? '0';

        // Enriched v4 template returns transfer `value` in smallest units.
        if (($payload['_tatum_enriched'] ?? false) && isset($payload['value'])) {
            return MoneyService::div((string) $payload['value'], bcpow('10', (string) $decimals, 0), $decimals);
        }

        // Legacy template returns a human-readable amount.
        if ($rawAmount && $rawAmount !== '0') {
            return MoneyService::formatToDecimals((string) $rawAmount, $decimals);
        }

        // Fallback: try to get from transaction details
        $txHash = $payload['txId'] ?? null;
        $chain  = $this->mapChain($payload['chain'] ?? '');

        if ($txHash && $chain && TatumService::isNativeCoin($currency)) {
            try {
                return $tatumService->getNativeAmountFromTx($chain, $txHash);
            } catch (\Exception $e) {
                Log::warning('ProcessTatumWebhook: could not extract amount from tx', [
                    'tx_hash'  => $txHash,
                    'currency' => $currency,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return MoneyService::formatToDecimals('0', $decimals);
    }

    // ─── Map Chain ────────────────────────────────────────────

    private function mapChain(string $chain): string
    {
        return match (strtoupper($chain)) {
            'TRON', 'TRX', 'TRON-MAINNET', 'TRON-TESTNET' => 'TRC20',
            'BSC', 'BNB', 'BSC-MAINNET', 'BSC-TESTNET' => 'BEP20',
            'ETH', 'ETHEREUM', 'ETHEREUM-MAINNET', 'ETHEREUM-SEPOLIA' => 'ERC20',
            default => $chain,
        };
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessTatumWebhook job permanently failed', [
            'event_id' => $this->eventId,
            'error'    => $exception->getMessage(),
        ]);

        TatumWebhookEvent::where('id', $this->eventId)
            ->update(['processing_error' => $exception->getMessage()]);
    }
}