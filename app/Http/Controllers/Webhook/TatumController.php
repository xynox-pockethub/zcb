<?php
// app/Http/Controllers/Webhook/TatumController.php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessTatumWebhook;
use App\Models\TatumWebhookEvent;
use App\Services\MoneyService;
use App\Services\TatumService;
use App\Support\LogSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TatumController extends Controller
{
    public function __construct(
        private TatumService $tatumService,
    ) {}

    public function handle(Request $request): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        $rawBody   = $request->getContent();
        $signature = $request->header('x-payload-hash', '');

        // FIX: Verify signature BEFORE any DB write
        if (!$this->tatumService->verifyWebhookSignature($rawBody, $signature)) {
            Log::warning('Invalid Tatum webhook signature', ['ip' => $request->ip()]);
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_SIGNATURE', 'message' => 'Invalid webhook signature'],
            ], 403);
        }

        $payload = $request->json()->all();
        // Enriched v4 templates wrap transfer fields in `data`; retain outer
        // metadata while normalizing downstream processing to one payload shape.
        if (isset($payload['data']) && is_array($payload['data'])) {
            $payload = array_merge($payload, $payload['data']);
            $payload['_tatum_enriched'] = true;
        }
        $txHash = $payload['txId'] ?? $payload['hash'] ?? null;
        $eventType = $payload['subscriptionType'] ?? 'UNKNOWN';

        // Skip mempool events
        if (isset($payload['mempool']) && $payload['mempool'] === true) {
            Log::info('Tatum mempool webhook — skipping', LogSanitizer::sanitize([
                'tx_hash'    => $txHash,
                'event_type' => $eventType,
            ]));
            return response('OK', 200);
        }

        // Feature 3: Accept both ADDRESS_EVENT (USDT) and ADDRESS_TRANSACTION (native)
        $supportedEventTypes = ['ADDRESS_EVENT', 'ADDRESS_TRANSACTION', 'INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'];
        if (!in_array($eventType, $supportedEventTypes)) {
            Log::info('Tatum webhook: unsupported event type', [
                'event_type' => $eventType,
            ]);
            return response('OK', 200);
        }

        // Fast-path duplicate check
        if ($txHash) {
            $alreadyProcessed = TatumWebhookEvent::where('tx_hash', $txHash)
                ->where('processed', true)
                ->exists();

            if ($alreadyProcessed) {
                Log::info('Duplicate Tatum webhook ignored (fast-path)',
                    LogSanitizer::sanitize(['tx_hash' => $txHash])
                );
                return response('OK', 200);
            }
        }

        // Detect chain and token type for logging
        $chain = $this->mapChain($payload['chain'] ?? '');
        $currency = strtoupper($payload['currency'] ?? $payload['asset'] ?? '');
        $tokenType = TatumService::isNativeCoin($currency) ? 'native_coin' : 'stablecoin';

        // Legacy templates use amount/address; enriched templates use value/to.
        $rawAmount = $payload['amount'] ?? $payload['value'] ?? null;
        $amount = null;
        if ($rawAmount !== null) {
            $decimals = $this->getDecimalsForCurrency($currency, $payload['chain'] ?? '');
            $amount = MoneyService::formatToDecimals((string) $rawAmount, $decimals);
        }

        // Store event — unique constraint on tx_hash catches race conditions
        try {
            $event = TatumWebhookEvent::create([
                'uuid'            => Str::uuid(),
                'subscription_id' => $request->header('x-subscription-id', ''),
                'event_type'      => $eventType,
                'chain'           => $chain,
                'token_type'      => $tokenType,
                'address'         => $payload['address'] ?? $payload['to'] ?? null,
                'tx_hash'         => $txHash,
                'amount'          => $amount,
                'raw_payload'     => $payload,
                'processed'       => false,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() === '23000') {
                Log::info('Duplicate Tatum webhook rejected at DB level',
                    LogSanitizer::sanitize(['tx_hash' => $txHash])
                );
                return response('OK', 200);
            }
            throw $e;
        }

        try {
            ProcessTatumWebhook::dispatch($event->id, $payload)
                ->onQueue('webhooks');
        } catch (\Throwable $e) {
            Log::error('Tatum webhook dispatch failed', LogSanitizer::sanitize([
                'event_id' => $event->id,
                'error'    => $e->getMessage(),
            ]));
            $event->markFailed($e->getMessage());
        }

        return response('OK', 200);
    }

    private function mapChain(string $chain): string
    {
        return match (strtoupper($chain)) {
            'TRON', 'TRX', 'TRON-MAINNET', 'TRON-TESTNET' => 'TRC20',
            'BSC', 'BNB', 'BSC-MAINNET', 'BSC-TESTNET' => 'BEP20',
            'ETH', 'ETHEREUM', 'ETHEREUM-MAINNET', 'ETHEREUM-SEPOLIA' => 'ERC20',
            default => $chain,
        };
    }

    private function getDecimalsForCurrency(string $currency, string $chain): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX'        => 6,
            'USDT'       => match (strtoupper($chain)) {
                'BSC', 'BNB' => 18,
                default      => 6,
            },
            default => 6,
        };
    }
}