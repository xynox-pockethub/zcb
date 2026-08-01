<?php
// app/Http/Controllers/Merchant/WebhookController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantWebhook;
use App\Models\WebhookLog;
use App\Services\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class WebhookController extends Controller
{
    public function __construct(
        private WebhookService $webhookService
    ) {}

    // ─── Get Webhook Config ───────────────────────────────────

    public function show(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $webhook  = MerchantWebhook::where('merchant_id', $merchant->id)->first();

        return response()->json([
            'success' => true,
            'data'    => $webhook ? $this->formatWebhook($webhook) : null,
        ]);
    }

    // ─── Save Webhook Config ──────────────────────────────────

    public function save(Request $request): JsonResponse
    {
        $request->validate([
            'url'                     => ['required', 'url', 'max:500'],
            'on_payment_detecting'    => ['sometimes', 'boolean'],
            'on_payment_confirmed'    => ['sometimes', 'boolean'],
            'on_payment_expired'      => ['sometimes', 'boolean'],
            'on_payment_partial'      => ['sometimes', 'boolean'],
            'on_payment_late'         => ['sometimes', 'boolean'],
            'on_settlement_credited'  => ['sometimes', 'boolean'],
            'on_payout_completed'     => ['sometimes', 'boolean'],
            'on_payout_failed'        => ['sometimes', 'boolean'],
            'on_conversion_completed' => ['sometimes', 'boolean'],
        ]);

        $merchant = $request->attributes->get('merchant');

        // FIX: Load existing webhook FIRST to check for existing secret
        //      Previous code used $webhook->secret before $webhook was defined
        $existing = MerchantWebhook::where('merchant_id', $merchant->id)->first();

        $webhook = MerchantWebhook::updateOrCreate(
            ['merchant_id' => $merchant->id],
            array_merge($request->only([
                'url',
                'on_payment_detecting',
                'on_payment_confirmed',
                'on_payment_expired',
                'on_payment_partial',
                'on_payment_late',
                'on_settlement_credited',
                'on_payout_completed',
                'on_payout_failed',
                'on_conversion_completed',
            ]), [
                // FIX: Use existing secret or generate new one
                'secret'    => $existing?->secret ?? Str::random(128),
                'is_active' => true,
            ])
        );

        return response()->json([
            'success' => true,
            'message' => 'Webhook configuration saved',
            'data'    => $this->formatWebhook($webhook),
        ]);
    }

    // ─── Regenerate Secret ────────────────────────────────────

    public function regenerateSecret(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $webhook  = MerchantWebhook::where('merchant_id', $merchant->id)->firstOrFail();

        $newSecret = Str::random(128);
        $webhook->update(['secret' => $newSecret]);

        return response()->json([
            'success' => true,
            'message' => 'Webhook secret regenerated',
            'data'    => ['secret' => $newSecret],
        ]);
    }

    // ─── Test Webhook ─────────────────────────────────────────

    public function test(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $webhook  = MerchantWebhook::where('merchant_id', $merchant->id)->first();

        if (!$webhook) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NO_WEBHOOK', 'message' => 'No webhook configured'],
            ], 422);
        }

        $currency  = $merchant->isInr() ? 'INR' : 'USDT';
        $amount    = $merchant->isInr() ? '1000.00' : '100.000000';
        $chainData = $merchant->isUsdt() ? ['chain' => 'TRC20'] : [];

        $this->webhookService->dispatch(
            $merchant->id,
            'payment.confirmed',
            array_merge([
                'payment_id'   => 'test-' . Str::uuid(),
                'order_id'     => 'TEST-ORDER-001',
                'amount'       => $amount,
                'currency'     => $currency,
                'net_amount'   => $merchant->isInr() ? '980.00' : '99.000000',
                'platform_fee' => $merchant->isInr() ? '20.00' : '1.000000',
                'status'       => 'confirmed',
                'test'         => true,
            ], $chainData)
        );

        return response()->json([
            'success' => true,
            'message' => 'Test webhook dispatched to ' . $webhook->url,
        ]);
    }

    // ─── Delivery History ─────────────────────────────────────

    public function history(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $logs = WebhookLog::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'logs'       => $logs->map(fn($l) => [
                    'id'              => $l->id,
                    'event_type'      => $l->event_type,
                    'url'             => $l->url,
                    'response_status' => $l->response_status,
                    'status'          => $l->status,
                    'attempt_number'  => $l->attempt_number,
                    'created_at'      => $l->created_at,
                ]),
                'pagination' => [
                    'total'        => $logs->total(),
                    'current_page' => $logs->currentPage(),
                    'last_page'    => $logs->lastPage(),
                ],
            ],
        ]);
    }

    // ─── Format Helper ────────────────────────────────────────

    private function formatWebhook(MerchantWebhook $webhook): array
    {
        return [
            'url'                     => $webhook->url,
            'secret_preview'          => substr($webhook->secret, 0, 8) . '...',
            'is_active'               => $webhook->is_active,
            'on_payment_detecting'    => $webhook->on_payment_detecting,
            'on_payment_confirmed'    => $webhook->on_payment_confirmed,
            'on_payment_expired'      => $webhook->on_payment_expired,
            'on_payment_partial'      => $webhook->on_payment_partial,
            'on_payment_late'         => $webhook->on_payment_late,
            'on_settlement_credited'  => $webhook->on_settlement_credited,
            'on_payout_completed'     => $webhook->on_payout_completed,
            'on_payout_failed'        => $webhook->on_payout_failed,
            'on_conversion_completed' => $webhook->on_conversion_completed,
            'last_success_at'         => $webhook->last_success_at,
            'last_failure_at'         => $webhook->last_failure_at,
            'consecutive_failures'    => $webhook->consecutive_failures,
        ];
    }
}