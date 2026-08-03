<?php
// app/Http/Controllers/Api/PaymentController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CreatePaymentRequest;
use App\Models\PaymentOrder;
use App\Services\MoneyService;
use App\Services\PaymentService;
use App\Services\TatumService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PaymentController extends Controller
{
    public function __construct(
        private PaymentService $paymentService
    ) {}

    // ─── Create Payment ───────────────────────────────────────

    public function store(CreatePaymentRequest $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $apiKey   = $request->attributes->get('api_key');

        if (!$apiKey->can_create_payment) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'FORBIDDEN',
                    'message' => 'API key does not have payment creation permission',
                ],
            ], 403);
        }

        try {
            $order = $this->paymentService->createUsdtOrder(
                $merchant,
                array_merge($request->validated(), ['created_via' => 'api'])
            );

            return response()->json([
                'success' => true,
                'data'    => $this->formatResponse($order),
            ], 201);

        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $e->getMessage(),
                ],
            ], 422);

        } catch (\Exception $e) {
            \Log::error("API payment creation failed: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'PAYMENT_CREATION_FAILED',
                    'message' => 'Failed to create payment order',
                ],
            ], 500);
        }
    }

    // ─── Get Payment ──────────────────────────────────────────

    public function show(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $apiKey   = $request->attributes->get('api_key');

        if (!$apiKey->can_read_payment) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'No permission to read payments'],
            ], 403);
        }

        $order = PaymentOrder::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => $this->formatResponse($order),
        ]);
    }

    // ─── Payment Status ───────────────────────────────────────

    public function status(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $apiKey   = $request->attributes->get('api_key');

        if (!$apiKey || !$apiKey->can_read_payment) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'No permission to read payments'],
            ], 403);
        }

        $order = PaymentOrder::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        $decimals = $order->getTokenDecimals();

        return response()->json([
            'success' => true,
            'data'    => [
                'status'           => $order->status,
                'currency'         => $order->currency,
                'chain'            => $order->chain,
                'token_type'       => $order->token_type ?? 'stablecoin',
                'requested_amount' => MoneyService::formatToDecimals($order->requested_amount, $decimals),
                'confirmations'    => $order->payment_confirmations ?? 0,
                'deposit_address'  => $order->deposit_address,
                'expires_at'       => $order->expires_at,
            ],
        ]);
    }

    // ─── Get Balance ──────────────────────────────────────────

    public function balance(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');
        $apiKey   = $request->attributes->get('api_key');

        if (!$apiKey->can_read_balance) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'No permission to read balance'],
            ], 403);
        }

        $wallet = $merchant->settlementWallet;

        return response()->json([
            'success' => true,
            'data'    => [
                'usdt' => [
                    'available' => MoneyService::formatToDecimals($wallet->usdt_available ?? '0', 6),
                    'pending'   => MoneyService::formatToDecimals($wallet->usdt_pending ?? '0', 6),
                    'locked'    => MoneyService::formatToDecimals($wallet->usdt_locked ?? '0', 6),
                ],
                'inr' => [
                    'available' => MoneyService::formatToDecimals($wallet->inr_available ?? '0', 2),
                    'pending'   => MoneyService::formatToDecimals($wallet->inr_pending ?? '0', 2),
                    'locked'    => MoneyService::formatToDecimals($wallet->inr_locked ?? '0', 2),
                ],
                // Feature 3: native coin balances
                'bnb' => [
                    'available' => MoneyService::formatToDecimals($wallet->bnb_available ?? '0', 18),
                    'pending'   => MoneyService::formatToDecimals($wallet->bnb_pending ?? '0', 18),
                    'locked'    => MoneyService::formatToDecimals($wallet->bnb_locked ?? '0', 18),
                ],
                'trx' => [
                    'available' => MoneyService::formatToDecimals($wallet->trx_available ?? '0', 6),
                    'pending'   => MoneyService::formatToDecimals($wallet->trx_pending ?? '0', 6),
                    'locked'    => MoneyService::formatToDecimals($wallet->trx_locked ?? '0', 6),
                ],
                'eth' => [
                    'available' => MoneyService::formatToDecimals($wallet->eth_available ?? '0', 18),
                    'pending'   => MoneyService::formatToDecimals($wallet->eth_pending ?? '0', 18),
                    'locked'    => MoneyService::formatToDecimals($wallet->eth_locked ?? '0', 18),
                ],
            ],
        ]);
    }

    // ─── Format Response ──────────────────────────────────────

    private function formatResponse(PaymentOrder $order): array
    {
        $decimals = $order->getTokenDecimals();
        $isNative = $order->isNativeCoin();

        // INR intent details are normalized platform data. The provider name,
        // provider order id and raw provider response never leave this API.
        if ($order->currency === 'INR') {
            return [
                'payment_id' => $order->uuid,
                'order_id' => $order->merchant_order_id,
                'currency' => 'INR',
                'status' => $order->status,
                'amount' => MoneyService::formatToDecimals($order->total_pay_amount, 2),
                'payment' => [
                    'type' => 'upi_intent',
                    'upi_uri' => $order->indpay_upi_uri,
                    // The UI generates its QR code from this value; do not expose provider qr_url.
                    'qr_data' => $order->indpay_upi_uri,
                ],
                'expires_at' => $order->expires_at,
                'created_at' => $order->created_at,
            ];
        }

        $data = [
            'payment_id'      => $order->uuid,
            'order_id'        => $order->merchant_order_id,
            'currency'        => $order->currency,
            'chain'           => $order->chain,
            'token_type'      => $order->token_type ?? 'stablecoin',
            'status'          => $order->status,
            'amount_breakdown'=> [
                'order_amount'  => MoneyService::formatToDecimals($order->requested_amount, $decimals),
                'gas_fee'       => MoneyService::formatToDecimals($order->gas_fee_usdt, 6),
                'total_to_pay'  => MoneyService::formatToDecimals($order->total_pay_amount, $decimals),
                'platform_fee'  => MoneyService::formatToDecimals($order->platform_fee_amount, $decimals),
                'net_merchant'  => MoneyService::formatToDecimals($order->net_merchant_amount, $decimals),
            ],
            'deposit_address' => $order->deposit_address,
            // Feature 3: QR string for native coins
            'qr_string'       => $this->buildQrString($order),
            'payment_url'     => route('payment.page', $order->uuid),
            'expires_at'      => $order->expires_at,
            'created_at'      => $order->created_at,
        ];

        return $data;
    }

    // ─── Build QR String ──────────────────────────────────────

    /**
     * Feature 3: QR string format for each currency/chain.
     *
     * USDT TRC20:  tron:{address}?amount={amount}&token=USDT
     * USDT BEP20:  ethereum:{address}?amount={amount}&token=USDT
     * USDT ERC20:  ethereum:{address}?amount={amount}&token=USDT
     * TRX:         tron:{address}?amount={amount}
     * BNB:         ethereum:{address}?amount={amount}
     * ETH:         ethereum:{address}?amount={amount}
     */
    private function buildQrString(PaymentOrder $order): string
    {
        if (!$order->deposit_address) return '';

        $decimals = $order->getTokenDecimals();
        $amount   = MoneyService::formatToDecimals($order->total_pay_amount, $decimals);
        $address  = $order->deposit_address;

        return match (true) {
            // USDT on each chain
            $order->currency === 'USDT' && $order->chain === 'TRC20'
                => "tron:{$address}?amount={$amount}&token=USDT",
            $order->currency === 'USDT' && in_array($order->chain, ['BEP20', 'ERC20'])
                => "ethereum:{$address}?amount={$amount}&token=USDT",

            // Native TRX
            $order->currency === 'TRX'
                => "tron:{$address}?amount={$amount}",

            // Native BNB
            $order->currency === 'BNB'
                => "ethereum:{$address}?amount={$amount}&network=bsc",

            // Native ETH
            $order->currency === 'ETH'
                => "ethereum:{$address}?amount={$amount}",

            default => $address,
        };
    }
}