<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\MerchantSettlementWallet;
use App\Models\PaymentOrder;
use App\Models\SettlementWalletLedger;
use App\Support\LogSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class IndpayPaymentService
{
    public function __construct(private IndpayService $indpay) {}

    /** Create a platform INR payment and obtain a provider UPI URI. */
    public function createPayin(Merchant $merchant, array $data, string $purpose = 'gateway'): PaymentOrder
    {
        $amount = MoneyService::formatToDecimals((string) $data['amount'], 2);
        $providerOrderId = 'CP' . now()->format('ymdHis') . strtoupper(Str::random(10));
        $expiry = now()->addMinutes((int) \App\Models\SystemSetting::get('inr_payment_expiry_minutes', 15));

        $order = DB::transaction(function () use ($merchant, $data, $amount, $providerOrderId, $purpose, $expiry) {
            return PaymentOrder::create([
                'uuid' => Str::uuid(),
                'merchant_id' => $merchant->id,
                'service_type' => 'inr_gateway',
                'merchant_order_id' => $data['order_id'],
                'currency' => 'INR',
                'requested_amount' => $amount,
                'total_pay_amount' => $amount,
                'gas_fee_usdt' => '0.000000',
                'platform_fee_percentage' => '0.0000',
                'platform_fee_amount' => '0.000000',
                'net_merchant_amount' => $amount,
                'required_confirmations' => 0,
                'sweep_status' => 'not_required',
                'inr_payment_method' => 'upi',
                'inr_provider' => 'indpay',
                'inr_payment_purpose' => $purpose,
                'indpay_order_id' => $providerOrderId,
                'status' => 'awaiting_payment',
                'expires_at' => $expiry,
                'customer_email' => $data['customer_email'] ?? null,
                'customer_name' => $data['customer_name'] ?? 'Customer',
                'customer_phone' => $data['customer_phone'] ?? null,
                'description' => $data['description'] ?? null,
                'callback_url' => $data['callback_url'] ?? null,
                'metadata' => $data['metadata'] ?? null,
                'created_via' => $data['created_via'] ?? 'api',
            ]);
        });

        try {
            $response = $this->indpay->createDeepLink([
                'order_id' => $providerOrderId,
                'amount' => $amount,
                'name' => $order->customer_name ?: 'Customer',
                'email' => $order->customer_email ?: 'customer@example.invalid',
                'mobile' => $order->customer_phone ?: '0000000000',
                'redirect_url' => config('services.indpay.return_url'),
            ]);
            $result = $response['result'] ?? [];
            $upiUri = $result['upi_uri'] ?? null;
            $returnedOrderId = (string) ($result['orderId'] ?? '');
            if (($response['status'] ?? false) !== true || blank($upiUri) || $returnedOrderId !== $providerOrderId) {
                throw new \RuntimeException('Indpay did not return a valid UPI intent');
            }
            $order->update(['indpay_upi_uri' => $upiUri, 'indpay_raw_response' => $response]);
            return $order->fresh();
        } catch (\Throwable $e) {
            $order->update(['status' => 'failed']);
            Log::error('Indpay payin creation failed', LogSanitizer::sanitize([
                'payment_id' => $order->uuid, 'error' => $e->getMessage(),
            ]));
            throw $e;
        }
    }

    /** Status API is authoritative; webhook data is never used to credit directly. */
    public function verifyAndCredit(PaymentOrder $order): PaymentOrder
    {
        if ($order->inr_provider !== 'indpay') throw new \InvalidArgumentException('Not an Indpay payment');
        if (in_array($order->status, ['completed', 'failed', 'expired'])) return $order;

        $response = $this->indpay->payinStatus($order->indpay_order_id, MoneyService::formatToDecimals($order->requested_amount, 2));
        $status = strtoupper((string) ($response['status'] ?? ''));
        if ($status !== 'SUCCESS') return $order;

        $amount = MoneyService::formatToDecimals((string) ($response['amount'] ?? '0'), 2);
        $expected = MoneyService::formatToDecimals($order->requested_amount, 2);
        $utr = (string) ($response['utr'] ?? $response['txn_id'] ?? '');
        if (MoneyService::compare($amount, $expected, 2) !== 0 || blank($utr)) {
            throw new \RuntimeException('Indpay success response has invalid amount or missing UTR');
        }

        DB::transaction(function () use ($order, $response, $amount, $utr) {
            $locked = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') return;
            if (PaymentOrder::where('indpay_utr', $utr)->where('id', '!=', $locked->id)->exists()) {
                throw new \RuntimeException('Indpay UTR was already used by another payment');
            }
            // New authoritative asset ledger. The legacy INR column update below
            // is retained temporarily for existing dashboard/API compatibility.
            app(AssetLedgerService::class)->credit(
                $locked->merchant_id, 'INR', $amount, 'payin_verified',
                'payment_order', $locked->id, 'indpay-payin:' . $locked->id,
                $locked->uuid, 'Verified INR pay-in'
            );

            $wallet = MerchantSettlementWallet::where('merchant_id', $locked->merchant_id)->lockForUpdate()->firstOrFail();
            $before = MoneyService::formatToDecimals($wallet->inr_available, 2);
            $after = MoneyService::add($before, $amount, 2);
            DB::table('merchant_settlement_wallets')->where('merchant_id', $locked->merchant_id)->update([
                'inr_available' => DB::raw('inr_available + ' . (float) $amount),
                'inr_total_received' => DB::raw('inr_total_received + ' . (float) $amount),
                'updated_at' => now(),
            ]);
            SettlementWalletLedger::create([
                'merchant_id' => $locked->merchant_id, 'currency' => 'INR',
                'entry_type' => 'credit_payment', 'amount' => $amount,
                'balance_before' => $before, 'balance_after' => $after,
                'reference_type' => 'payment_order', 'reference_id' => $locked->id,
                'reference_uuid' => $locked->uuid, 'description' => 'Verified INR pay-in', 'created_by' => 'system',
            ]);
            $locked->update([
                'received_amount' => $amount, 'payment_tx_hash' => $utr,
                'indpay_utr' => $utr, 'indpay_raw_response' => $response,
                'provider_verified_at' => now(), 'payment_confirmed_at' => now(), 'status' => 'completed',
            ]);
        });
        return $order->fresh();
    }
}
