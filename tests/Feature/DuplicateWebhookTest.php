<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Merchant;
use App\Models\MerchantSettlementWallet;
use App\Models\PaymentOrder;
use App\Models\BlockchainTransaction;

class DuplicateWebhookTest extends TestCase
{
    public function test_duplicate_webhook_processed_once()
    {
        // Skip on non-MySQL DB because migrations include MySQL-specific statements
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Requires MySQL DB connection for full migration compatibility');
        }

        // Ensure fresh migrations (runs only in MySQL test environments)
        $this->artisan('migrate:fresh');

        // Create merchant
        $merchant = Merchant::create([
            'uuid' => 'test-merchant-dup',
            'account_type' => 'usdt',
            'business_name' => 'Dup Merchant',
            'email' => 'dup@example.test',
            'status' => 'active',
            'password' => bcrypt('password'),
        ]);

        MerchantSettlementWallet::create([
            'merchant_id' => $merchant->id,
            'usdt_available' => 0,
            'usdt_pending' => 0,
            'usdt_locked' => 0,
            'inr_available' => 0,
            'inr_pending' => 0,
            'inr_locked' => 0,
        ]);

        // Create a payment order that is awaiting payment
        $order = PaymentOrder::create([
            'uuid' => 'po-dup-1',
            'merchant_id' => $merchant->id,
            'service_type' => 'usdt_gateway',
            'merchant_order_id' => 'm-1',
            'currency' => 'USDT',
            'chain' => 'TRC20',
            'requested_amount' => 10,
            'gas_fee_usdt' => 0.01,
            'total_pay_amount' => 10.01,
            'platform_fee_percentage' => 1,
            'platform_fee_amount' => 0.1,
            'net_merchant_amount' => 9.89,
            'required_confirmations' => 1,
            'sweep_status' => 'pending',
            'status' => 'awaiting_payment',
        ]);

        $paymentService = $this->app->make(\App\Services\PaymentService::class);

        $txHash = '0xdeadbeef';
        $amount = 10.0;
        $blockNumber = 12345;

        // Call the handler twice in quick succession
        $paymentService->handlePaymentDetected($order, $txHash, $amount, $blockNumber);
        $paymentService->handlePaymentDetected($order->fresh(), $txHash, $amount, $blockNumber);

        // Assert only one blockchain transaction created
        $txCount = BlockchainTransaction::where('tx_hash', $txHash)->count();
        $this->assertEquals(1, $txCount, 'Expected exactly one BlockchainTransaction for tx_hash');

        // Assert merchant pending increased only once
        $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)->first();
        $this->assertEquals(9.89, (float) $wallet->usdt_pending);
    }
}
