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

        $payload     = $request->json()->all();
        $txHash      = $payload['txId'] ?? null;
        $eventType   = $payload['subscriptionType'] ?? 'UNKNOWN';

        // Skip mempool events
        if (isset($payload['mempool']) && $payload['mempool'] === true) {
            Log::info('Tatum mempool webhook — skipping', LogSanitizer::sanitize([
                'tx_hash'    => $txHash,
                'event_type' => $eventType,
            ]));
            return response('OK', 200);
        }

        // Feature 3: Accept both ADDRESS_EVENT (USDT) and ADDRESS_TRANSACTION (native)
        $supportedEventTypes = ['ADDRESS_EVENT', 'ADDRESS_TRANSACTION'];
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
        $chain     = $this->mapChain($payload['chain'] ?? '');
        $currency  = strtoupper($payload['currency'] ?? '');
        $tokenType = TatumService::isNativeCoin($currency) ? 'native_coin' : 'stablecoin';

        // Determine amount for logging
        $amount = null;
        if (isset($payload['amount'])) {
            $decimals = $this->getDecimalsForCurrency($currency, $payload['chain'] ?? '');
            $amount   = MoneyService::formatToDecimals($payload['amount'], $decimals);
        }

        // Store event — unique constraint on tx_hash catches race conditions
        try {
            $event = TatumWebhookEvent::create([
                'uuid'            => Str::uuid(),
                'subscription_id' => $request->header('x-subscription-id', ''),
                'event_type'      => $eventType,
                'chain'           => $chain,
                'token_type'      => $tokenType,
                'address'         => $payload['address'] ?? null,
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
            'TRON', 'TRX'     => 'TRC20',
            'BSC', 'BNB'      => 'BEP20',
            'ETH', 'ETHEREUM' => 'ERC20',
            default           => $chain,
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