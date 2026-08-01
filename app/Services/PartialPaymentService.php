<?php
// app/Services/PartialPaymentService.php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\MerchantSettlementWallet;
use App\Models\PaymentOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PartialPaymentService
{
    public function handlePartialPayment(
        PaymentOrder $order,
        string       $txHash,
        string       $received
    ): void {
        // Feature 3: Use correct decimals for currency
        $decimals    = $order->getTokenDecimals();
        $receivedStr = MoneyService::formatToDecimals($received, $decimals);
        $shortfall   = MoneyService::sub(
            (string) $order->total_pay_amount,
            $receivedStr,
            $decimals
        );

        DB::transaction(function () use (
            $order, $txHash, $receivedStr, $shortfall, $decimals
        ) {
            $lockedOrder = PaymentOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder) return;

            if (in_array($lockedOrder->status, [
                'partial', 'detecting', 'confirmed',
                'sweeping', 'completed', 'late_payment',
            ])) {
                return;
            }

            $lockedOrder->update([
                'status'            => 'partial',
                'is_partial'        => true,
                'partial_shortfall' => $shortfall,
                'received_amount'   => $receivedStr,
                'payment_tx_hash'   => $txHash,
                'partial_action'    => 'pending_decision',
            ]);

            try {
                BlockchainTransaction::create([
                    'uuid'                   => Str::uuid(),
                    'payment_order_id'       => $lockedOrder->id,
                    'merchant_id'            => $lockedOrder->merchant_id,
                    'tx_type'                => 'customer_payment',
                    'chain'                  => $lockedOrder->chain,
                    'token'                  => $lockedOrder->currency,
                    'from_address'           => 'unknown',
                    'to_address'             => $lockedOrder->deposit_address,
                    'amount'                 => $receivedStr,
                    'tx_hash'                => $txHash,
                    'required_confirmations' => $lockedOrder->required_confirmations,
                    'status'                 => 'confirming',
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() !== '23000') throw $e;
            }

            $partialNet = $this->estimatePartialNet($lockedOrder, $receivedStr);

            // Feature 3: Use correct currency field
            $currency  = strtolower($lockedOrder->currency);
            $pendField = "{$currency}_pending";

            DB::statement(
                "UPDATE merchant_settlement_wallets
                 SET {$pendField} = {$pendField} + ?
                 WHERE merchant_id = ?",
                [$partialNet, $lockedOrder->merchant_id]
            );
        });
    }

    public function acceptPartialPayment(
        PaymentOrder   $order,
        PaymentService $paymentService
    ): void {
        $decimals    = $order->getTokenDecimals();
        $received    = MoneyService::formatToDecimals($order->received_amount, $decimals);
        $originalNet = MoneyService::formatToDecimals($order->net_merchant_amount, $decimals);
        $newNet      = $this->estimatePartialNet($order, $received);
        $difference  = MoneyService::sub($originalNet, $newNet, $decimals);

        DB::transaction(function () use (
            $order, $received, $newNet, $difference, $decimals
        ) {
            $lockedOrder = PaymentOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder || $lockedOrder->partial_action === 'accepted') {
                return;
            }

            $gasFee    = MoneyService::formatToDecimals($lockedOrder->gas_fee_usdt, $decimals);
            $afterGas  = MoneyService::sub($received, $gasFee, $decimals);
            $feeAmount = MoneyService::percent(
                $afterGas, $lockedOrder->platform_fee_percentage, $decimals
            );

            $lockedOrder->update([
                'net_merchant_amount' => $newNet,
                'platform_fee_amount' => $feeAmount,
                'partial_action'      => 'accepted',
                'partial_decided_at'  => now(),
                'partial_decided_by'  => 'merchant',
            ]);

            if (MoneyService::compare($difference, '0', $decimals) > 0) {
                // Feature 3: Use correct currency field
                $currency  = strtolower($lockedOrder->currency);
                $pendField = "{$currency}_pending";

                DB::statement(
                    "UPDATE merchant_settlement_wallets
                     SET {$pendField} = {$pendField} - ?
                     WHERE merchant_id = ?",
                    [$difference, $lockedOrder->merchant_id]
                );
            }
        });

        $paymentService->handlePaymentConfirmed($order->fresh());
    }

    public function estimatePartialNet(PaymentOrder $order, string $received): string
    {
        // Feature 3: Use correct decimals
        $decimals = $order->getTokenDecimals();
        $gasFee   = MoneyService::formatToDecimals($order->gas_fee_usdt, $decimals);

        // For native coins: gas_fee_usdt is 0, so afterGas = received
        $afterGas = MoneyService::sub($received, $gasFee, $decimals);

        if (MoneyService::compare($afterGas, '0', $decimals) < 0) {
            $afterGas = MoneyService::formatToDecimals('0', $decimals);
        }

        $feeAmount = MoneyService::percent(
            $afterGas, $order->platform_fee_percentage, $decimals
        );

        return MoneyService::sub($afterGas, $feeAmount, $decimals);
    }
}