<?php
// app/Services/FeeService.php

namespace App\Services;

use App\Models\FeeLedger;
use App\Models\PaymentOrder;
use App\Models\PlatformProfitTracker;
use Illuminate\Support\Str;

class FeeService
{
    /**
     * Record fees after payment confirmation.
     *
     * Feature 3: Native coin payments have NO gas fee (no separate gas needed
     * since the native coin IS the payment token).
     * Platform fee is recorded in the native coin currency.
     */
    public function recordFees(PaymentOrder $order): void
    {
        $mainWalletId = $order->hdAddress?->main_wallet_id;
        $isNative     = $order->isNativeCoin();
        $currency     = strtoupper($order->currency);
        $decimals     = $order->getTokenDecimals();

        // ── Gas fee (USDT orders only) ────────────────────────
        // Native coin orders don't have a separate gas fee
        if (!$isNative && MoneyService::compare($order->gas_fee_usdt, '0', 6) > 0) {
            FeeLedger::create([
                'uuid'           => Str::uuid(),
                'fee_type'       => 'customer_gas_fee',
                'currency'       => 'USDT',
                'amount'         => MoneyService::formatToDecimals($order->gas_fee_usdt, 6),
                'reference_type' => 'payment_order',
                'reference_id'   => $order->id,
                'merchant_id'    => $order->merchant_id,
                'chain'          => $order->chain,
                'main_wallet_id' => $mainWalletId,
            ]);

            PlatformProfitTracker::create([
                'uuid'              => Str::uuid(),
                'service_type'      => 'usdt_gateway',
                'profit_type'       => 'customer_gas_fee',
                'currency'          => 'USDT',
                'amount'            => MoneyService::formatToDecimals($order->gas_fee_usdt, 6),
                'merchant_id'       => $order->merchant_id,
                'reference_type'    => 'payment_order',
                'reference_id'      => $order->id,
                'physical_location' => 'main_wallet',
                'main_wallet_id'    => $mainWalletId,
                'chain'             => $order->chain,
            ]);
        }

        // ── Platform fee (all currencies) ─────────────────────
        if (MoneyService::compare($order->platform_fee_amount, '0', $decimals) > 0) {
            $feeType      = $isNative ? 'native_coin_platform_fee' : 'merchant_platform_fee';
            $serviceType  = $isNative
                ? strtolower($currency) . '_gateway'  // bnb_gateway, trx_gateway, eth_gateway
                : 'usdt_gateway';

            $feeAmountStr = MoneyService::formatToDecimals($order->platform_fee_amount, $decimals);

            FeeLedger::create([
                'uuid'           => Str::uuid(),
                'fee_type'       => $feeType,
                'currency'       => $currency,
                'amount'         => $feeAmountStr,
                'reference_type' => 'payment_order',
                'reference_id'   => $order->id,
                'merchant_id'    => $order->merchant_id,
                'chain'          => $order->chain,
                'main_wallet_id' => $mainWalletId,
            ]);

            PlatformProfitTracker::create([
                'uuid'              => Str::uuid(),
                'service_type'      => $serviceType,
                'profit_type'       => $isNative ? 'native_coin_platform_fee' : 'merchant_platform_fee',
                'currency'          => $currency,
                'amount'            => $feeAmountStr,
                'merchant_id'       => $order->merchant_id,
                'reference_type'    => 'payment_order',
                'reference_id'      => $order->id,
                'physical_location' => 'main_wallet',
                'main_wallet_id'    => $mainWalletId,
                'chain'             => $order->chain,
            ]);
        }
    }
}