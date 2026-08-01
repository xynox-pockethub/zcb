<?php
// app/Http/Controllers/Merchant/PaymentController.php

namespace App\Http\Controllers\Merchant;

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

    // ─── List Payments ────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $query = PaymentOrder::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('currency')) {
            $query->where('currency', strtoupper($request->currency));
        }
        if ($request->filled('chain')) {
            $query->where('chain', strtoupper($request->chain));
        }
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }
        if ($request->filled('order_id')) {
            $query->where('merchant_order_id', $request->order_id);
        }

        $payments = $query->paginate($request->input('per_page', 20));

        return response()->json([
            'success' => true,
            'data'    => [
                'payments'   => $payments->map(fn($p) => $this->formatOrder($p)),
                'pagination' => [
                    'total'        => $payments->total(),
                    'per_page'     => $payments->perPage(),
                    'current_page' => $payments->currentPage(),
                    'last_page'    => $payments->lastPage(),
                ],
            ],
        ]);
    }

    // ─── Create Payment ───────────────────────────────────────

    public function store(CreatePaymentRequest $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        try {
            $order = $this->paymentService->createUsdtOrder(
                $merchant,
                array_merge($request->validated(), ['created_via' => 'merchant_panel'])
            );

            return response()->json([
                'success' => true,
                'message' => 'Payment order created successfully',
                'data'    => $this->formatOrderDetail($order),
            ], 201);

        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], 422);
        }
    }

    // ─── Get Payment Detail ───────────────────────────────────

    public function show(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $order = PaymentOrder::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => $this->formatOrderDetail($order),
        ]);
    }

    // ─── Payment Status ───────────────────────────────────────

    public function status(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        // FIX: Enforce merchant ownership
        $order = PaymentOrder::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => [
                'payment_id'    => $order->uuid,
                'status'        => $order->status,
                'currency'      => $order->currency,
                'confirmations' => $order->payment_confirmations,
                'required'      => $order->required_confirmations,
                'percentage'    => $order->required_confirmations > 0
                    ? min(100, round(
                        ($order->payment_confirmations / $order->required_confirmations) * 100
                    ))
                    : 0,
                'expires_at' => $order->expires_at,
                'is_expired' => $order->isExpired(),
            ],
        ]);
    }

    // ─── Accept Partial ───────────────────────────────────────

    public function acceptPartial(Request $request, string $uuid): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $order = PaymentOrder::where('uuid', $uuid)
            ->where('merchant_id', $merchant->id)
            ->where('status', 'partial')
            ->firstOrFail();

        if ($order->partial_action !== null
            && $order->partial_action !== 'pending_decision') {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ALREADY_DECIDED',
                    'message' => 'Partial payment decision already made',
                ],
            ], 422);
        }

        if ($order->isExpired()) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'ORDER_EXPIRED', 'message' => 'Payment order has expired'],
            ], 422);
        }

        try {
            $this->paymentService->acceptPartialPayment($order);
            $decimals = $order->getTokenDecimals();

            return response()->json([
                'success' => true,
                'message' => 'Partial payment accepted and processing',
                'data'    => [
                    'new_net_amount' => MoneyService::formatToDecimals(
                        $order->fresh()->net_merchant_amount, $decimals
                    ),
                ],
            ]);

        } catch (\Exception $e) {
            \Log::error("acceptPartial failed for order #{$order->id}: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'PROCESSING_ERROR', 'message' => 'Failed to process'],
            ], 500);
        }
    }

    // ─── Format Helpers ───────────────────────────────────────

    private function formatOrder(PaymentOrder $order): array
    {
        $decimals = $order->getTokenDecimals();

        return [
            'id'         => $order->uuid,
            'order_id'   => $order->merchant_order_id,
            'currency'   => $order->currency,
            'chain'      => $order->chain,
            'token_type' => $order->token_type ?? 'stablecoin',
            'amount'     => MoneyService::formatToDecimals($order->requested_amount, $decimals),
            'net_amount' => MoneyService::formatToDecimals($order->net_merchant_amount, $decimals),
            'status'     => $order->status,
            'created_at' => $order->created_at,
            'expires_at' => $order->expires_at,
        ];
    }

    private function formatOrderDetail(PaymentOrder $order): array
    {
        $decimals = $order->getTokenDecimals();
        $isNative = $order->isNativeCoin();

        $data = [
            'payment_id'       => $order->uuid,
            'order_id'         => $order->merchant_order_id,
            'service_type'     => $order->service_type,
            'currency'         => $order->currency,
            'chain'            => $order->chain,
            'token_type'       => $order->token_type ?? 'stablecoin',
            'status'           => $order->status,
            'amount_breakdown' => [
                'requested_amount' => MoneyService::formatToDecimals($order->requested_amount, $decimals),
                'gas_fee'          => $isNative
                    ? '0' // No gas fee for native coins
                    : MoneyService::formatToDecimals($order->gas_fee_usdt, 6),
                'total_to_pay'     => MoneyService::formatToDecimals($order->total_pay_amount, $decimals),
                'platform_fee'     => MoneyService::formatToDecimals($order->platform_fee_amount, $decimals),
                'platform_fee_pct' => MoneyService::formatToDecimals($order->platform_fee_percentage, 4),
                'net_merchant'     => MoneyService::formatToDecimals($order->net_merchant_amount, $decimals),
            ],
            'deposit_address'  => $order->deposit_address,
            'qr_string'        => $this->buildQrString($order),
            'confirmations'    => [
                'current'  => $order->payment_confirmations,
                'required' => $order->required_confirmations,
            ],
            'tx_hash'          => $order->payment_tx_hash,
            'processing_status' => match ($order->sweep_status) {
                'not_required' => 'not_required',
                'pending'      => 'processing',
                'gas_sent'     => 'processing',
                'in_progress'  => 'processing',
                'completed'    => 'completed',
                'failed'       => 'failed',
                default        => 'processing',
            },
            'payment_url'      => route('payment.page', $order->uuid),
            'expires_at'       => $order->expires_at,
            'created_at'       => $order->created_at,
            'customer'         => [
                'name'  => $order->customer_name,
                'email' => $order->customer_email,
                'phone' => $order->customer_phone,
            ],
            'description'      => $order->description,
            'metadata'         => $order->metadata,
        ];

        return $data;
    }

    /**
     * Feature 3: QR string for all currencies.
     */
    private function buildQrString(PaymentOrder $order): string
    {
        if (!$order->deposit_address) return '';

        $decimals = $order->getTokenDecimals();
        $amount   = MoneyService::formatToDecimals($order->total_pay_amount, $decimals);
        $address  = $order->deposit_address;

        return match (true) {
            $order->currency === 'USDT' && $order->chain === 'TRC20'
                => "tron:{$address}?amount={$amount}&token=USDT",
            $order->currency === 'USDT' && in_array($order->chain, ['BEP20', 'ERC20'])
                => "ethereum:{$address}?amount={$amount}&token=USDT",
            $order->currency === 'TRX'
                => "tron:{$address}?amount={$amount}",
            $order->currency === 'BNB'
                => "ethereum:{$address}?amount={$amount}&network=bsc",
            $order->currency === 'ETH'
                => "ethereum:{$address}?amount={$amount}",
            default => $address,
        };
    }
}