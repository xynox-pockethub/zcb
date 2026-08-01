<?php
// app/Services/RateService.php

namespace App\Services;

use App\Models\ConversionRate;
use App\Models\MerchantExchangeConfig;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RateService
{
    private const RATE_CACHE_KEY    = 'current_usdt_inr_rate';
    private const NATIVE_CACHE_TTL  = 300; // 5 minutes for native coin prices

    // CoinGecko IDs for native coins
    private array $coinGeckoIds = [
        'BNB' => 'binancecoin',
        'TRX' => 'tron',
        'ETH' => 'ethereum',
    ];

    // ─── Get Active USDT/INR Rate ─────────────────────────────

    public function getCurrentRate(): ConversionRate
    {
        try {
            return ConversionRate::getActive();
        } catch (\Exception $e) {
            throw new \RuntimeException(
                'Exchange rate not available. Please try again later.'
            );
        }
    }

    // ─── Get USDT/INR Merchant Rate ───────────────────────────

    public function getMerchantRate(int $merchantId, string $direction): array
    {
        $baseRate   = $this->getCurrentRate();
        $config     = $this->getMerchantExchangeConfig($merchantId, $direction);
        $midRateStr = MoneyService::formatToDecimals($baseRate->mid_rate, 6);

        $rateOffsetStr = MoneyService::formatToDecimals($config['rate_offset'] ?? 0, 6);
        $spreadPct     = (float) ($config['spread_pct'] ?? 0.5);
        $spreadAmountStr = MoneyService::percent($midRateStr, $spreadPct, 6);

        if ($direction === 'usdt_to_inr') {
            $tmp = MoneyService::sub($midRateStr, $spreadAmountStr, 8);
            $tmp = MoneyService::add($tmp, $rateOffsetStr, 8);
            $effectiveRateStr = MoneyService::formatToDecimals($tmp, 6);
        } else {
            // inr_to_usdt
            $tmp = MoneyService::add($midRateStr, $spreadAmountStr, 8);
            $tmp = MoneyService::add($tmp, $rateOffsetStr, 8);
            $effectiveRateStr = MoneyService::formatToDecimals($tmp, 6);
        }

        return [
            'mid_rate'       => $midRateStr,
            'rate_offset'    => $rateOffsetStr,
            'spread_pct'     => $spreadPct,
            'effective_rate' => $effectiveRateStr,
            'source'         => $baseRate->source,
            'valid_from'     => $baseRate->valid_from,
            'direction'      => $direction,
        ];
    }

    // ─── Feature: Get Native Coin USD Price ───────────────────

    /**
     * Get live USD price for BNB, TRX, or ETH.
     * Uses CoinGecko — same source as GasFeeService.
     * Cached for 5 minutes to avoid API rate limits.
     *
     * Returns price as BCMath string with 6 decimals.
     * e.g. BNB = "580.123456"
     */
    public function getNativeCoinUsdPrice(string $currency): string
    {
        $currency = strtoupper($currency);
        $coinId   = $this->coinGeckoIds[$currency]
            ?? throw new \InvalidArgumentException("Unknown native coin: {$currency}");

        $cacheKey = "native_coin_usd_price:{$currency}";

        return Cache::remember($cacheKey, self::NATIVE_CACHE_TTL, function () use ($coinId, $currency) {
            try {
                $response = Http::timeout(10)
                    ->get('https://api.coingecko.com/api/v3/simple/price', [
                        'ids'           => $coinId,
                        'vs_currencies' => 'usd',
                    ]);

                if ($response->failed()) {
                    throw new \RuntimeException("CoinGecko API error: " . $response->status());
                }

                $price = $response->json("{$coinId}.usd");

                if (!$price || (float) $price <= 0) {
                    throw new \RuntimeException("CoinGecko returned invalid price for {$currency}");
                }

                return MoneyService::formatToDecimals((string) $price, 6);

            } catch (\Exception $e) {
                Log::warning("getNativeCoinUsdPrice failed for {$currency}: " . $e->getMessage());

                // Fallback to GasFeeTracker cached price
                $cached = \App\Models\GasFeeTracker::where('chain', $this->getChainForCurrency($currency))
                    ->value('native_token_price_usd');

                if ($cached && (float) $cached > 0) {
                    Log::info("Using GasFeeTracker cached price for {$currency}: {$cached}");
                    return MoneyService::formatToDecimals((string) $cached, 6);
                }

                throw new \RuntimeException(
                    "{$currency} price unavailable. Please try again later."
                );
            }
        });
    }

    // ─── Get Native Coin INR Price ────────────────────────────

    /**
     * Convert native coin USD price to INR using current USDT/INR rate.
     * BNB_INR = BNB_USD × USDT_INR_rate
     * (USDT ≈ 1 USD, so USDT/INR rate approximates USD/INR rate)
     */
    public function getNativeCoinInrPrice(string $currency): string
    {
        $usdPrice   = $this->getNativeCoinUsdPrice($currency);
        $usdtInrRate= MoneyService::formatToDecimals($this->getCurrentRate()->mid_rate, 6);

        // native_INR = native_USD × USDT_INR
        return MoneyService::mul($usdPrice, $usdtInrRate, 6);
    }

    // ─── Get Merchant Rate for Native Coin → INR ─────────────

    /**
     * Apply merchant-specific spread to native coin INR price.
     *
     * For native→INR:
     *   base_inr_price = BNB_USD × USDT_INR_mid_rate
     *   spread reduces the INR merchant receives
     *   effective_rate = base_inr_price × (1 - spread%)
     */
    public function getMerchantRateForNative(
        int    $merchantId,
        string $currency     // BNB, TRX, ETH
    ): array {
        $currency   = strtoupper($currency);
        $direction  = strtolower($currency) . '_to_inr'; // bnb_to_inr etc

        $config     = $this->getMerchantExchangeConfig($merchantId, $direction);

        // Get live USD price
        $usdPriceStr = $this->getNativeCoinUsdPrice($currency);

        // Get USDT/INR mid rate
        $usdtInrRate = MoneyService::formatToDecimals($this->getCurrentRate()->mid_rate, 6);

        // Base INR price: native_USD × USDT_INR
        $baseInrPriceStr = MoneyService::mul($usdPriceStr, $usdtInrRate, 6);

        // Apply rate offset (in INR)
        $rateOffsetStr = MoneyService::formatToDecimals($config['rate_offset'] ?? '0', 6);

        // Apply spread (reduces INR received by merchant)
        $spreadPct       = (float) ($config['spread_pct'] ?? 0.5);
        $spreadAmountStr = MoneyService::percent($baseInrPriceStr, $spreadPct, 6);

        // effective_rate = base - spread + offset
        $tmp              = MoneyService::sub($baseInrPriceStr, $spreadAmountStr, 8);
        $tmp              = MoneyService::add($tmp, $rateOffsetStr, 8);
        $effectiveRateStr = MoneyService::formatToDecimals($tmp, 6);

        return [
            'currency'        => $currency,
            'direction'       => $direction,
            'usd_price'       => $usdPriceStr,
            'usdt_inr_rate'   => $usdtInrRate,
            'base_inr_price'  => $baseInrPriceStr,
            'rate_offset'     => $rateOffsetStr,
            'spread_pct'      => $spreadPct,
            'effective_rate'  => $effectiveRateStr,    // INR per 1 native coin (after spread)
            'source'          => 'coingecko',
            'mid_rate'        => $baseInrPriceStr,     // For display consistency
        ];
    }

    /**
     * Get merchant rate for INR → native coin conversion.
     *
     * For INR → BNB:
     *   base_inr_per_bnb = BNB_USD × USDT_INR_mid_rate
     *   spread INCREASES the cost (merchant pays more INR per BNB)
     *   effective_rate = base_inr_per_bnb × (1 + spread%)
     *   gross_bnb = inr_amount / effective_rate
     *
     * The spread here works opposite to native→INR:
     *   native→INR: spread reduces INR received (platform gains)
     *   INR→native: spread increases INR cost (platform gains)
     */
    public function getMerchantRateForInrToNative(
        int    $merchantId,
        string $toCurrency   // BNB, TRX, ETH
    ): array {
        $toCurrency = strtoupper($toCurrency);
        $direction  = 'inr_to_' . strtolower($toCurrency); // inr_to_bnb etc

        $config = $this->getMerchantExchangeConfig($merchantId, $direction);

        // Get live USD price of native coin
        $usdPriceStr = $this->getNativeCoinUsdPrice($toCurrency);

        // Get USDT/INR mid rate
        $usdtInrRate = MoneyService::formatToDecimals($this->getCurrentRate()->mid_rate, 6);

        // Base INR cost per native coin (mid rate)
        $baseInrPerCoinStr = MoneyService::mul($usdPriceStr, $usdtInrRate, 6);

        // Apply rate offset
        $rateOffsetStr = MoneyService::formatToDecimals($config['rate_offset'] ?? '0', 6);

        // Apply spread — INCREASES cost for merchant (platform gains spread)
        $spreadPct       = (float) ($config['spread_pct'] ?? 0.5);
        $spreadAmountStr = MoneyService::percent($baseInrPerCoinStr, $spreadPct, 6);

        // effective INR per coin = base + spread + offset (more expensive for merchant)
        $tmp              = MoneyService::add($baseInrPerCoinStr, $spreadAmountStr, 8);
        $tmp              = MoneyService::add($tmp, $rateOffsetStr, 8);
        $effectiveRateStr = MoneyService::formatToDecimals($tmp, 6);

        return [
            'currency'        => $toCurrency,
            'direction'       => $direction,
            'usd_price'       => $usdPriceStr,
            'usdt_inr_rate'   => $usdtInrRate,
            'base_inr_per_coin'=> $baseInrPerCoinStr,
            'rate_offset'     => $rateOffsetStr,
            'spread_pct'      => $spreadPct,
            'effective_rate'  => $effectiveRateStr,   // INR per 1 native coin (with spread)
            'mid_rate'        => $baseInrPerCoinStr,  // INR per 1 native coin (no spread)
            'source'          => 'coingecko',
        ];
    }

    /**
     * Calculate INR → native coin preview.
     *
     * Example: 50,000 INR → BNB
     *   BNB_USD = 580.00
     *   USDT_INR = 84.25
     *   base_inr_per_bnb = 580.00 × 84.25 = 48,865.00
     *   spread = 48,865 × 0.5% = 244.33
     *   effective_rate = 48,865 + 244.33 = 49,109.33 INR/BNB
     *
     *   fee_deduct_from = 'input' (fee deducted from INR before conversion):
     *     fee_inr = 50,000 × 0.5% = 250 INR
     *     net_inr_for_conversion = 50,000 - 250 = 49,750 INR
     *     gross_bnb = 49,750 / 49,109.33 = 1.01304 BNB
     *     net_bnb = 1.01304 BNB (all goes to merchant)
     *
     *   fee_deduct_from = 'output' (fee deducted from BNB output):
     *     gross_bnb = 50,000 / 49,109.33 = 1.01818 BNB
     *     fee_bnb = 1.01818 × 0.5% = 0.00509 BNB
     *     net_bnb = 1.01818 - 0.00509 = 1.01309 BNB
     */
    private function calculateInrToNativePreview(
        int    $merchantId,
        string $direction,   // inr_to_bnb, inr_to_trx, inr_to_eth
        string $fromAmount   // INR amount (2 decimals)
    ): array {
        $toCurrency   = strtoupper(substr($direction, 7)); // BNB, TRX, ETH
        $toDecimals   = $this->getNativeDecimals($toCurrency);
        $fromDecimals = 2; // INR

        $rateData = $this->getMerchantRateForInrToNative($merchantId, $toCurrency);
        $config   = $this->getMerchantExchangeConfig($merchantId, $direction);

        $feePct      = (float) ($config['fee_percentage'] ?? 0.5);
        $feeFixed    = (float) ($config['fee_fixed'] ?? 0);
        $feeFrom     = $config['fee_deduct_from'] ?? 'input';
        $feeType     = $config['fee_type'] ?? 'percentage';

        $effectiveRate = $rateData['effective_rate']; // INR per native coin

        if ($feeFrom === 'input') {
            // Deduct fee from INR first, then convert remainder
            [$feeAmount, $netInrForConversion, $feeCurrency] = $this->calculateFee(
                $fromAmount, $feePct, $feeFixed, $feeType, 'input', 'INR'
            );

            // Convert net INR to native coin
            $grossNative = MoneyService::div($netInrForConversion, $effectiveRate, $toDecimals + 4);
            $netNative   = MoneyService::formatToDecimals($grossNative, $toDecimals);
            $grossOutput = $netNative;

            return [
                'direction'        => $direction,
                'from_currency'    => 'INR',
                'to_currency'      => $toCurrency,
                'from_amount'      => MoneyService::formatToDecimals($fromAmount, $fromDecimals),
                'fee_amount'       => $feeAmount,
                'fee_currency'     => 'INR',
                'inr_after_fee'    => $netInrForConversion,
                'gross_output'     => $grossOutput,
                'net_output'       => $netNative,
                'effective_rate'   => $effectiveRate,   // INR per 1 native coin
                'mid_rate'         => $rateData['mid_rate'],
                'usd_price'        => $rateData['usd_price'],
                'usdt_inr_rate'    => $rateData['usdt_inr_rate'],
                'spread_pct'       => $rateData['spread_pct'],
                'rate_offset'      => $rateData['rate_offset'],
                'rate_source'      => 'coingecko',
                'fee_deduct_from'  => 'input',
                'rate_valid_for'   => 30,
            ];

        } else {
            // Convert full INR amount, then deduct fee from native output
            $grossNative = MoneyService::div($fromAmount, $effectiveRate, $toDecimals + 4);
            $grossOutput = MoneyService::formatToDecimals($grossNative, $toDecimals);

            [$feeAmount, $netOutput, $feeCurrency] = $this->calculateFee(
                $grossOutput, $feePct, $feeFixed, $feeType, 'output', $toCurrency
            );

            return [
                'direction'        => $direction,
                'from_currency'    => 'INR',
                'to_currency'      => $toCurrency,
                'from_amount'      => MoneyService::formatToDecimals($fromAmount, $fromDecimals),
                'fee_amount'       => $feeAmount,
                'fee_currency'     => $toCurrency,
                'inr_after_fee'    => MoneyService::formatToDecimals($fromAmount, $fromDecimals),
                'gross_output'     => $grossOutput,
                'net_output'       => $netOutput,
                'effective_rate'   => $effectiveRate,
                'mid_rate'         => $rateData['mid_rate'],
                'usd_price'        => $rateData['usd_price'],
                'usdt_inr_rate'    => $rateData['usdt_inr_rate'],
                'spread_pct'       => $rateData['spread_pct'],
                'rate_offset'      => $rateData['rate_offset'],
                'rate_source'      => 'coingecko',
                'fee_deduct_from'  => 'output',
                'rate_valid_for'   => 30,
            ];
        }
    }

    // Update calculatePreview() to handle new directions:
    public function calculatePreview(
        int    $merchantId,
        string $direction,
        string $fromAmount
    ): array {
        return match (true) {
            in_array($direction, ['bnb_to_inr', 'trx_to_inr', 'eth_to_inr'])
                => $this->calculateNativeCoinPreview($merchantId, $direction, $fromAmount),

            in_array($direction, ['inr_to_bnb', 'inr_to_trx', 'inr_to_eth'])
                => $this->calculateInrToNativePreview($merchantId, $direction, $fromAmount),

            default
                => $this->calculateStablecoinPreview($merchantId, $direction, $fromAmount),
        };
    }

    // Also update getMerchantExchangeConfig() default config for new directions:
    private function getDefaultConfig(string $direction): array
    {
        $spreadSettingMap = [
            'usdt_to_inr' => 'usdt_inr_spread_default_pct',
            'inr_to_usdt' => 'usdt_inr_spread_default_pct',
            'bnb_to_inr'  => 'bnb_to_inr_spread_default_pct',
            'trx_to_inr'  => 'trx_to_inr_spread_default_pct',
            'eth_to_inr'  => 'eth_to_inr_spread_default_pct',
            'inr_to_bnb'  => 'inr_to_bnb_spread_default_pct',
            'inr_to_trx'  => 'inr_to_trx_spread_default_pct',
            'inr_to_eth'  => 'inr_to_eth_spread_default_pct',
        ];

        $minAmountMap = [
            'usdt_to_inr' => SystemSetting::get('exchange_min_usdt', 10),
            'inr_to_usdt' => SystemSetting::get('exchange_min_inr', 500),
            'bnb_to_inr'  => SystemSetting::get('exchange_min_bnb', 0.01),
            'trx_to_inr'  => SystemSetting::get('exchange_min_trx', 10),
            'eth_to_inr'  => SystemSetting::get('exchange_min_eth', 0.005),
            'inr_to_bnb'  => SystemSetting::get('exchange_min_inr_to_bnb', 500),
            'inr_to_trx'  => SystemSetting::get('exchange_min_inr_to_trx', 500),
            'inr_to_eth'  => SystemSetting::get('exchange_min_inr_to_eth', 500),
        ];

        $feeFromMap = [
            'inr_to_bnb' => 'input',
            'inr_to_trx' => 'input',
            'inr_to_eth' => 'input',
        ];

        return [
            'enabled'        => true,
            'rate_offset'    => '0',
            'spread_pct'     => SystemSetting::get($spreadSettingMap[$direction] ?? 'usdt_inr_spread_default_pct', 0.5),
            'fee_type'       => 'percentage',
            'fee_percentage' => '0.5',
            'fee_fixed'      => '0',
            'fee_deduct_from'=> $feeFromMap[$direction] ?? 'output',
            'min_amount'     => (string) ($minAmountMap[$direction] ?? '0'),
        ];
    }

    // ─── Calculate Preview ────────────────────────────────────

    /**
     * Unified preview calculation.
     * Routes to correct method based on direction.
     *
     * Supported directions:
     *   usdt_to_inr, inr_to_usdt
     *   bnb_to_inr, trx_to_inr, eth_to_inr
     */
    // public function calculatePreview(
    //     int    $merchantId,
    //     string $direction,
    //     string $fromAmount
    // ): array {
    //     // Route native coin directions to native preview
    //     if (in_array($direction, ['bnb_to_inr', 'trx_to_inr', 'eth_to_inr'])) {
    //         return $this->calculateNativeCoinPreview($merchantId, $direction, $fromAmount);
    //     }

    //     // Existing USDT ↔ INR preview
    //     return $this->calculateStablecoinPreview($merchantId, $direction, $fromAmount);
    // }

    // ─── Stablecoin Preview (USDT ↔ INR) — Existing logic ────

    private function calculateStablecoinPreview(
        int    $merchantId,
        string $direction,
        string $fromAmount
    ): array {
        $rateData      = $this->getMerchantRate($merchantId, $direction);
        $config        = $this->getMerchantExchangeConfig($merchantId, $direction);
        $effectiveRate = $rateData['effective_rate'];
        $feePct        = (float) ($config['fee_percentage'] ?? 0.5);
        $feeFixed      = (float) ($config['fee_fixed'] ?? 0);
        $feeFrom       = $config['fee_deduct_from'] ?? 'output';
        $feeType       = $config['fee_type'] ?? 'percentage';

        if ($direction === 'usdt_to_inr') {
            $grossRaw    = MoneyService::mul($fromAmount, $effectiveRate, 8);
            $grossOutput = MoneyService::formatToDecimals($grossRaw, 2);

            [$feeAmount, $netOutput, $feeCurrency] = $this->calculateFee(
                $grossOutput, $feePct, $feeFixed, $feeType, $feeFrom, 'INR'
            );

            return [
                'direction'     => $direction,
                'from_currency' => 'USDT',
                'to_currency'   => 'INR',
                'from_amount'   => MoneyService::formatToDecimals($fromAmount, 6),
                'gross_output'  => $grossOutput,
                'fee_amount'    => $feeAmount,
                'fee_currency'  => $feeCurrency,
                'net_output'    => $netOutput,
                'effective_rate'=> $effectiveRate,
                'mid_rate'      => $rateData['mid_rate'],
                'spread_pct'    => $rateData['spread_pct'],
                'rate_offset'   => $rateData['rate_offset'],
                'rate_source'   => $rateData['source'],
                'rate_valid_for'=> 30,
            ];
        } else {
            // inr_to_usdt
            $grossRaw    = MoneyService::div($fromAmount, $effectiveRate, 12);
            $grossOutput = MoneyService::formatToDecimals($grossRaw, 6);

            [$feeAmount, $netOutput, $feeCurrency] = $this->calculateFee(
                $grossOutput, $feePct, $feeFixed, $feeType, $feeFrom, 'USDT'
            );

            return [
                'direction'     => $direction,
                'from_currency' => 'INR',
                'to_currency'   => 'USDT',
                'from_amount'   => MoneyService::formatToDecimals($fromAmount, 2),
                'gross_output'  => $grossOutput,
                'fee_amount'    => $feeAmount,
                'fee_currency'  => $feeCurrency,
                'net_output'    => $netOutput,
                'effective_rate'=> $effectiveRate,
                'mid_rate'      => $rateData['mid_rate'],
                'spread_pct'    => $rateData['spread_pct'],
                'rate_offset'   => $rateData['rate_offset'],
                'rate_source'   => $rateData['source'],
                'rate_valid_for'=> 30,
            ];
        }
    }

    // ─── Native Coin Preview (BNB/TRX/ETH → INR) ─────────────

    /**
     * Calculate preview for native coin → INR conversion.
     *
     * Example: 1 BNB → INR
     *   BNB_USD = 580.00
     *   USDT_INR = 84.25
     *   base_inr = 580.00 × 84.25 = 48,865.00 INR
     *   spread = 48,865 × 0.5% = 244.33 INR
     *   effective_rate = 48,865 - 244.33 = 48,620.67 INR per BNB
     *   gross_inr = 1 BNB × 48,620.67 = 48,620.67 INR
     *   fee = 48,620.67 × 0.5% = 243.10 INR
     *   net_inr = 48,620.67 - 243.10 = 48,377.57 INR
     */
    private function calculateNativeCoinPreview(
        int    $merchantId,
        string $direction,   // bnb_to_inr, trx_to_inr, eth_to_inr
        string $fromAmount
    ): array {
        // Extract currency from direction (bnb_to_inr → BNB)
        $currency = strtoupper(explode('_', $direction)[0]); // BNB, TRX, ETH
        $decimals = $this->getNativeDecimals($currency);

        $rateData  = $this->getMerchantRateForNative($merchantId, $currency);
        $config    = $this->getMerchantExchangeConfig($merchantId, $direction);
        $feePct    = (float) ($config['fee_percentage'] ?? 0.5);
        $feeFixed  = (float) ($config['fee_fixed'] ?? 0);
        $feeFrom   = $config['fee_deduct_from'] ?? 'output';
        $feeType   = $config['fee_type'] ?? 'percentage';

        // gross_inr = fromAmount × effective_rate_per_coin
        // effective_rate is already in INR per native coin (spread applied)
        $grossRaw    = MoneyService::mul($fromAmount, $rateData['effective_rate'], 8);
        $grossOutput = MoneyService::formatToDecimals($grossRaw, 2); // INR 2 decimals

        [$feeAmount, $netOutput, $feeCurrency] = $this->calculateFee(
            $grossOutput, $feePct, $feeFixed, $feeType, $feeFrom, 'INR'
        );

        return [
            'direction'      => $direction,
            'from_currency'  => $currency,
            'to_currency'    => 'INR',
            'from_amount'    => MoneyService::formatToDecimals($fromAmount, $decimals),
            'gross_output'   => $grossOutput,
            'fee_amount'     => $feeAmount,
            'fee_currency'   => $feeCurrency,
            'net_output'     => $netOutput,
            'effective_rate' => $rateData['effective_rate'],   // INR per 1 native coin
            'mid_rate'       => $rateData['mid_rate'],         // Base INR price before spread
            'usd_price'      => $rateData['usd_price'],        // USD price of native coin
            'usdt_inr_rate'  => $rateData['usdt_inr_rate'],    // USDT/INR rate used
            'spread_pct'     => $rateData['spread_pct'],
            'rate_offset'    => $rateData['rate_offset'],
            'rate_source'    => 'coingecko',
            'rate_valid_for' => 30,
        ];
    }

    // ─── Update Rates ─────────────────────────────────────────

    public function updateRates(): ConversionRate
    {
        $rates = [];

        $sources = [
            'coingecko' => fn() => $this->fetchFromCoinGecko(),
            'binance'   => fn() => $this->fetchFromBinance(),
            'wazirx'    => fn() => $this->fetchFromWazirX(),
        ];

        foreach ($sources as $source => $fetcher) {
            try {
                $rate = $fetcher();
                if ($rate > 0) {
                    $rates[$source] = $rate;
                }
            } catch (\Exception $e) {
                Log::warning("Rate fetch failed from {$source}: " . $e->getMessage());
            }
        }

        if (empty($rates)) {
            throw new \RuntimeException('All rate sources failed. Cannot update rates.');
        }

        $midRate   = $this->calculateMedian(array_values($rates));
        $spreadPct = (float) SystemSetting::get('usdt_inr_spread_default_pct', 0.5);

        $midRateStr      = MoneyService::formatToDecimals($midRate, 6);
        $spreadAmountStr = MoneyService::percent($midRateStr, $spreadPct, 6);

        ConversionRate::where('is_active', true)->update([
            'is_active'   => false,
            'valid_until' => now(),
        ]);

        $newRate = ConversionRate::create([
            'pair'              => 'USDT_INR',
            'mid_rate'          => $midRateStr,
            'buy_rate'          => MoneyService::sub($midRateStr, $spreadAmountStr, 6),
            'sell_rate'         => MoneyService::add($midRateStr, $spreadAmountStr, 6),
            'spread_percentage' => $spreadPct,
            'source'            => count($rates) > 1 ? 'multi' : array_key_first($rates),
            'is_active'         => true,
            'valid_from'        => now(),
            'valid_until'       => null,
        ]);

        // Clear USDT/INR cache
        Cache::forget(self::RATE_CACHE_KEY);

        // Also clear native coin price caches (they depend on USDT/INR rate)
        foreach (['BNB', 'TRX', 'ETH'] as $coin) {
            Cache::forget("native_coin_usd_price:{$coin}");
        }

        Log::info("Exchange rate updated", [
            'mid_rate'    => $newRate->mid_rate,
            'buy_rate'    => $newRate->buy_rate,
            'sell_rate'   => $newRate->sell_rate,
            'sources_used'=> array_keys($rates),
        ]);

        return $newRate;
    }

    // ─── Rate Sources ─────────────────────────────────────────

    private function fetchFromCoinGecko(): float
    {
        $response = Http::timeout(10)
            ->get('https://api.coingecko.com/api/v3/simple/price', [
                'ids'           => 'tether',
                'vs_currencies' => 'inr',
            ]);

        if ($response->failed()) {
            throw new \RuntimeException("CoinGecko API error: " . $response->status());
        }

        $rate = $response->json('tether.inr');
        if (!$rate || $rate <= 0) {
            throw new \RuntimeException("CoinGecko returned invalid rate");
        }

        return (float) $rate;
    }

    private function fetchFromBinance(): float
    {
        $usdInrResponse = Http::timeout(10)
            ->get('https://api.exchangerate-api.com/v4/latest/USD');

        if ($usdInrResponse->failed()) {
            throw new \RuntimeException("Exchange rate API error");
        }

        $usdInr = $usdInrResponse->json('rates.INR');
        if (!$usdInr || $usdInr <= 0) {
            throw new \RuntimeException("Invalid USD/INR rate from Binance proxy");
        }

        return (float) $usdInr;
    }

    private function fetchFromWazirX(): float
    {
        $response = Http::timeout(10)
            ->get('https://api.wazirx.com/sapi/v1/ticker/24hr', [
                'symbol' => 'usdtinr',
            ]);

        if ($response->failed()) {
            throw new \RuntimeException("WazirX API error: " . $response->status());
        }

        $rate = $response->json()['lastPrice'] ?? null;
        if (!$rate || (float) $rate <= 0) {
            throw new \RuntimeException("WazirX returned invalid rate");
        }

        return (float) $rate;
    }

    // ─── Merchant Config ──────────────────────────────────────

    private function getMerchantExchangeConfig(int $merchantId, string $direction): array
    {
        $config = MerchantExchangeConfig::where('merchant_id', $merchantId)->first();

        if (!$config) {
            return $this->getDefaultConfig($direction);
        }

        try {
            return $config->getConfigFor($direction);
        } catch (\InvalidArgumentException $e) {
            return $this->getDefaultConfig($direction);
        }
    }

    // private function getDefaultConfig(string $direction): array
    // {
    //     $spreadKey = str_replace('_to_', '_to_', $direction);
    //     $spreadKey = str_replace(['usdt', 'inr', 'bnb', 'trx', 'eth'], '', $spreadKey);

    //     return [
    //         'enabled'        => true,
    //         'rate_offset'    => '0',
    //         'spread_pct'     => SystemSetting::get(
    //             str_replace('_to_inr', '_to_inr_spread_default_pct', $direction) ?? 'usdt_inr_spread_default_pct',
    //             0.5
    //         ),
    //         'fee_type'       => 'percentage',
    //         'fee_percentage' => '0.5',
    //         'fee_fixed'      => '0',
    //         'fee_deduct_from'=> 'output',
    //         'min_amount'     => '0',
    //     ];
    // }

    // ─── Fee Calculation ──────────────────────────────────────

    private function calculateFee(
        string $grossAmount,
        float  $feePct,
        float  $feeFixed,
        string $feeType,
        string $feeFrom,
        string $feeCurrency
    ): array {
        $outputDecimals = $feeCurrency === 'INR' ? 2 : 6;
        $grossStr       = MoneyService::formatToDecimals($grossAmount, $outputDecimals);

        $feeAmountStr = match ($feeType) {
            'percentage' => MoneyService::percent($grossStr, $feePct, $outputDecimals),
            'fixed'      => MoneyService::formatToDecimals($feeFixed, $outputDecimals),
            'both'       => MoneyService::add(
                MoneyService::percent($grossStr, $feePct, $outputDecimals),
                MoneyService::formatToDecimals($feeFixed, $outputDecimals),
                $outputDecimals
            ),
            default => MoneyService::percent($grossStr, $feePct, $outputDecimals),
        };

        $netAmountStr = MoneyService::sub($grossStr, $feeAmountStr, $outputDecimals);

        return [$feeAmountStr, $netAmountStr, $feeCurrency];
    }

    // ─── Median Calculation ───────────────────────────────────

    private function calculateMedian(array $values): string
    {
        if (empty($values)) {
            throw new \InvalidArgumentException('Cannot calculate median of empty array');
        }

        sort($values);
        $count  = count($values);
        $middle = (int) floor($count / 2);

        if ($count % 2 === 0) {
            return MoneyService::div(
                MoneyService::add(
                    (string) $values[$middle - 1],
                    (string) $values[$middle],
                    8
                ),
                '2',
                6
            );
        }

        return MoneyService::formatToDecimals((string) $values[$middle], 6);
    }

    // ─── Helpers ──────────────────────────────────────────────

    private function getChainForCurrency(string $currency): string
    {
        return match (strtoupper($currency)) {
            'BNB' => 'BEP20',
            'TRX' => 'TRC20',
            'ETH' => 'ERC20',
            default => throw new \InvalidArgumentException("Unknown currency: {$currency}"),
        };
    }

    private function getNativeDecimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX'        => 6,
            default      => 6,
        };
    }
}