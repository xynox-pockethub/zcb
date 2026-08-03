<?php
// app/Http/Controllers/Merchant/ExchangeController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Conversion;
use App\Models\MerchantExchangeConfig;
use App\Models\SystemSetting;
use App\Services\ExchangeService;
use App\Services\IndpayPaymentService;
use App\Services\MoneyService;
use App\Services\RateService;
use App\Services\TatumService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class ExchangeController extends Controller
{
    // All supported directions
    private const SUPPORTED_DIRECTIONS = [
        'usdt_to_inr',
        'inr_to_usdt',
    ];

    private const FROM_CURRENCY = [
        'usdt_to_inr' => 'USDT',
        'inr_to_usdt' => 'INR',
    ];

    private const TO_CURRENCY = [
        'usdt_to_inr' => 'INR',
        'inr_to_usdt' => 'USDT',
    ];

    public function __construct(
        private ExchangeService      $exchangeService,
        private RateService          $rateService,
        private TwoFactorService     $twoFactorService,
        private IndpayPaymentService $indpayPayments
    ) {}

    // ─── Get Rate + Preview ───────────────────────────────────

    /**
     * GET /merchant/exchange/rate
     *
     * Supported directions:
     *   usdt_to_inr, inr_to_usdt
     *   bnb_to_inr, trx_to_inr, eth_to_inr
     */
    public function getRate(Request $request): JsonResponse
    {
        $request->validate([
            'direction' => ['required', 'in:' . implode(',', self::SUPPORTED_DIRECTIONS)],
            'amount'    => ['required', 'numeric', 'gt:0'],
        ]);

        $merchant  = $request->attributes->get('merchant');
        $direction = $request->direction;
        if (!$this->isDirectionAllowedForMerchant($merchant, $direction)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'DIRECTION_NOT_ALLOWED',
                    'message' => $this->directionRestrictionMessage($merchant),
                ],
            ], 422);
        }
        $currency  = self::FROM_CURRENCY[$direction];
        $decimals  = $this->getDecimals($currency);

        // Format amount as string
        $amountStr = MoneyService::formatToDecimals((string) $request->amount, $decimals);

        // Get minimum for this direction
        $config = MerchantExchangeConfig::where('merchant_id', $merchant->id)->first();
        $minAmountStr = $this->getMinAmount($direction, $config, $decimals);

        if (bccomp($amountStr, $minAmountStr, $decimals) < 0) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'BELOW_MINIMUM',
                    'message' => "Minimum conversion is {$minAmountStr} {$currency}",
                ],
            ], 422);
        }

        // Check direction is enabled for merchant
        if ($config) {
            $dirConfig = $config->getConfigFor($direction);
            if (!($dirConfig['enabled'] ?? true)) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'DIRECTION_DISABLED',
                        'message' => "This conversion direction is disabled for your account",
                    ],
                ], 422);
            }
        }

        try {
            $preview = $this->rateService->calculatePreview(
                $merchant->id, $direction, $amountStr
            );

            $responseData = [
                'direction'        => $direction,
                'from_currency'    => $preview['from_currency'],
                'to_currency'      => $preview['to_currency'],
                'from_amount'      => $amountStr,
                'gross_output'     => $preview['gross_output'],
                'fee_amount'       => $preview['fee_amount'],
                'fee_currency'     => $preview['fee_currency'],
                'net_output'       => $preview['net_output'],
                'effective_rate'   => $preview['effective_rate'],
                'mid_rate'         => $preview['mid_rate'],
                'spread_pct'       => $preview['spread_pct'],
                'rate_source'      => $preview['rate_source'],
                'rate_valid_for'   => 30,
                'rate_valid_until' => now()->addSeconds(30)->toIso8601String(),
            ];

            // Add native coin specific fields
            if (isset($preview['usd_price'])) {
                $responseData['usd_price']     = $preview['usd_price'];
                $responseData['usdt_inr_rate'] = $preview['usdt_inr_rate'];
            }

            return response()->json([
                'success' => true,
                'data'    => $responseData,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'RATE_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 503);
        }
    }

    /** Create a merchant-owned INR exchange deposit. This is distinct from an
     * INR customer gateway payment and is available to both account types. */
    public function createInrDeposit(Request $request): JsonResponse
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
        ]);
        $merchant = $request->attributes->get('merchant');
        $amount = MoneyService::formatToDecimals((string) $request->amount, 2);
        try {
            $order = $this->indpayPayments->createPayin($merchant, [
                'order_id' => 'EXD-' . strtoupper((string) \Illuminate\Support\Str::uuid()),
                'amount' => $amount, 'customer_name' => $request->name,
                'customer_email' => $request->email, 'customer_phone' => $request->mobile,
                'description' => 'INR exchange deposit', 'created_via' => 'merchant_panel',
            ], 'exchange_deposit');
            return response()->json(['success' => true, 'data' => [
                'deposit_id' => $order->uuid, 'currency' => 'INR', 'amount' => $amount,
                'status' => $order->status, 'payment' => [
                    'type' => 'upi_intent', 'upi_uri' => $order->indpay_upi_uri,
                    'qr_data' => $order->indpay_upi_uri,
                ], 'expires_at' => $order->expires_at,
            ]], 201);
        } catch (\Throwable $e) {
            \Log::error('INR exchange deposit creation failed', ['merchant_id' => $merchant->id, 'error' => $e->getMessage()]);
            return response()->json(['success' => false, 'error' => ['code' => 'DEPOSIT_CREATION_FAILED', 'message' => 'Could not create INR deposit']], 503);
        }
    }

    // ─── Execute Conversion ───────────────────────────────────

    /**
     * POST /merchant/exchange/convert
     *
     * Requires 2FA for all conversions.
     * Supported: usdt_to_inr, inr_to_usdt, bnb_to_inr, trx_to_inr, eth_to_inr
     */
    public function convert(Request $request): JsonResponse
    {
        $request->validate([
            'direction'   => ['required', 'in:' . implode(',', self::SUPPORTED_DIRECTIONS)],
            'from_amount' => ['required', 'numeric', 'gt:0'],
            'two_fa_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $merchant  = $request->attributes->get('merchant');
        $direction = $request->direction;
        if (!$this->isDirectionAllowedForMerchant($merchant, $direction)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'DIRECTION_NOT_ALLOWED',
                    'message' => $this->directionRestrictionMessage($merchant),
                ],
            ], 422);
        }
        $currency  = self::FROM_CURRENCY[$direction];
        $decimals  = $this->getDecimals($currency);
        $amountStr = MoneyService::formatToDecimals((string) $request->from_amount, $decimals);

        // 2FA required
        if (!$merchant->hasTwoFactor()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_REQUIRED',
                    'message' => 'Please enable 2FA before making conversions',
                ],
            ], 403);
        }

        if ($this->twoFactorService->isLocked($merchant)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => '2FA_LOCKED', 'message' => 'Too many failed 2FA attempts'],
            ], 429);
        }

        if (!$this->twoFactorService->verify($merchant, $request->two_fa_code)) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'INVALID_2FA', 'message' => 'Invalid 2FA code'],
            ], 422);
        }

        try {
            $conversion = $this->exchangeService->convert(
                $merchant, $direction, $amountStr
            );

            $this->exchangeService->sendConversionWebhook($conversion, $merchant);

            return response()->json([
                'success' => true,
                'message' => 'Conversion completed successfully',
                'data'    => $this->formatConversion($conversion),
            ], 201);

        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'VALIDATION_ERROR', 'message' => $e->getMessage()],
            ], 422);

        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'CONVERSION_FAILED', 'message' => $e->getMessage()],
            ], 503);

        } catch (\Exception $e) {
            \Log::error("Conversion failed for merchant #{$merchant->id}: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'SERVER_ERROR', 'message' => 'Conversion failed. Please try again.'],
            ], 500);
        }
    }

    // ─── Conversion History ───────────────────────────────────

    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'from_date'  => ['sometimes', 'date'],
            'to_date'    => ['sometimes', 'date'],
            'direction'  => ['sometimes', 'in:' . implode(',', self::SUPPORTED_DIRECTIONS)],
            'per_page'   => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $merchant = $request->attributes->get('merchant');

        $query = Conversion::where('merchant_id', $merchant->id)
            ->orderByDesc('created_at');

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }
        if ($request->filled('direction')) {
            $from = self::FROM_CURRENCY[$request->direction];
            $to   = self::TO_CURRENCY[$request->direction];
            $query->where('from_currency', $from)->where('to_currency', $to);
        }

        $conversions = $query->paginate($request->input('per_page', 20));

        // Summary per direction
        $stats = Conversion::where('merchant_id', $merchant->id)
            ->where('status', 'completed')
            ->selectRaw('
                from_currency, to_currency, fee_currency,
                COUNT(*) as count,
                SUM(from_amount) as total_from,
                SUM(to_amount) as total_to,
                SUM(fee_amount) as total_fees
            ')
            ->groupBy('from_currency', 'to_currency', 'fee_currency')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'conversions' => $conversions->map(fn($c) => $this->formatConversion($c)),
                'pagination'  => [
                    'total'        => $conversions->total(),
                    'per_page'     => $conversions->perPage(),
                    'current_page' => $conversions->currentPage(),
                    'last_page'    => $conversions->lastPage(),
                ],
                'summary' => $stats->map(fn($s) => [
                    'direction'  => "{$s->from_currency}→{$s->to_currency}",
                    'count'      => (int) $s->count,
                    'total_from' => MoneyService::formatToDecimals(
                        $s->total_from ?? '0',
                        $this->getDecimals($s->from_currency)
                    ),
                    'total_to'   => MoneyService::formatToDecimals(
                        $s->total_to ?? '0',
                        $this->getDecimals($s->to_currency)
                    ),
                    'total_fees' => MoneyService::formatToDecimals(
                        $s->total_fees ?? '0',
                        $this->getDecimals($s->fee_currency)
                    ),
                ]),
            ],
        ]);
    }

    // ─── Format Helpers ───────────────────────────────────────

    private function formatConversion(Conversion $conversion): array
    {
        $fromDecimals = $this->getDecimals($conversion->from_currency);
        $toDecimals   = $this->getDecimals($conversion->to_currency);
        $feeDecimals  = $this->getDecimals($conversion->fee_currency);

        return [
            'id'             => $conversion->uuid,
            'direction'      => "{$conversion->from_currency}→{$conversion->to_currency}",
            'from_currency'  => $conversion->from_currency,
            'to_currency'    => $conversion->to_currency,
            'from_amount'    => MoneyService::formatToDecimals($conversion->from_amount, $fromDecimals),
            'to_amount'      => MoneyService::formatToDecimals($conversion->to_amount, $toDecimals),
            'effective_rate' => MoneyService::formatToDecimals($conversion->effective_rate, 6),
            'mid_rate'       => MoneyService::formatToDecimals($conversion->market_mid_rate, 6),
            'spread_pct'     => MoneyService::formatToDecimals($conversion->spread_percentage, 4),
            'fee_amount'     => MoneyService::formatToDecimals($conversion->fee_amount, $feeDecimals),
            'fee_currency'   => $conversion->fee_currency,
            'payout_mode'    => $conversion->payout_mode,
            'payout_status'  => $conversion->payout_status,
            'payout_reference' => $conversion->payout_reference,
            'payout_settled_at' => $conversion->payout_settled_at,
            'status'         => $conversion->status,
            'completed_at'   => $conversion->completed_at,
            'created_at'     => $conversion->created_at,
        ];
    }

    private function getDecimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> 6,
            'INR'        => 2,
            default      => 6,
        };
    }

    private function getMinAmount(string $direction, ?MerchantExchangeConfig $config, int $decimals): string
    {
        if ($config) {
            try {
                $dirConfig = $config->getConfigFor($direction);
                $min       = $dirConfig['min_amount'] ?? null;
                if ($min !== null) {
                    return MoneyService::formatToDecimals((string) $min, $decimals);
                }
            } catch (\Exception $e) {}
        }

        $settingKey = match ($direction) {
            'usdt_to_inr' => 'exchange_min_usdt',
            'inr_to_usdt' => 'exchange_min_inr',
            default       => 'exchange_min_usdt',
        };

        return MoneyService::formatToDecimals(
            (string) SystemSetting::get($settingKey, '0'),
            $decimals
        );
    }

    private function isDirectionAllowedForMerchant($merchant, string $direction): bool
    {
        $accountType = strtolower((string) ($merchant->account_type ?? ''));
        $allowed = $accountType === 'usdt' ? 'usdt_to_inr' : 'inr_to_usdt';

        return $direction === $allowed;
    }

    private function directionRestrictionMessage($merchant): string
    {
        return strtolower((string) ($merchant->account_type ?? '')) === 'usdt'
            ? 'USDT merchants can only convert USDT to INR.'
            : 'INR merchants can only convert INR to USDT.';
    }
}