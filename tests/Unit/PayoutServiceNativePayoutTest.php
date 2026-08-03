<?php

namespace Tests\Unit;

use App\Models\BlockchainTransaction;
use App\Models\MainWallet;
use App\Models\Merchant;
use App\Models\MerchantPayoutSetting;
use App\Models\MerchantSettlementWallet;
use App\Models\Payout;
use App\Services\PayoutService;
use App\Services\TatumService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PayoutServiceNativePayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        Schema::dropIfExists('payouts');
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->string('initiated_by', 20)->default('merchant');
            $table->string('currency', 20);
            $table->decimal('gross_amount', 18, 6);
            $table->decimal('gas_fee', 18, 6)->default(0);
            $table->decimal('net_amount', 18, 6);
            $table->string('chain', 20)->nullable();
            $table->string('to_wallet_address', 100)->nullable();
            $table->unsignedBigInteger('withdrawal_address_id')->nullable();
            $table->unsignedBigInteger('from_main_wallet_id')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->unsignedBigInteger('conversion_id')->nullable();
            $table->string('status', 50)->default('pending');
            $table->text('failure_reason')->nullable();
            $table->tinyInteger('retry_count')->default(0);
            $table->tinyInteger('max_retries')->default(3);
            $table->timestamp('next_retry_at')->nullable();
            $table->boolean('requires_approval')->default(false);
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->boolean('two_fa_verified')->default(false);
            $table->timestamp('two_fa_verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('settlement_wallet_ledger');
        Schema::create('settlement_wallet_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('currency', 20);
            $table->string('entry_type', 50);
            $table->decimal('amount', 18, 6);
            $table->decimal('balance_before', 18, 6);
            $table->decimal('balance_after', 18, 6);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->char('reference_uuid', 36)->nullable();
            $table->text('description')->nullable();
            $table->string('created_by', 50)->default('system');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function test_create_payout_for_native_currency_sends_native_tx(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Native Test Merchant',
            'email' => 'native@example.com',
            'password' => bcrypt('native-secret'),
            'status' => 'active',
        ]);

        MerchantPayoutSetting::create([
            'merchant_id' => $merchant->id,
            'min_withdrawal_bnb' => '0',
            'max_withdrawal_bnb' => '100',
            'daily_limit_bnb' => '100',
        ]);

        MerchantSettlementWallet::create([
            'merchant_id' => $merchant->id,
            'bnb_available' => '1.500000000000000000',
            'bnb_locked' => '0',
            'bnb_pending' => '0',
        ]);

        $mainWallet = MainWallet::create([
            'uuid' => (string) Str::uuid(),
            'label' => 'native-main',
            'chain' => 'BEP20',
            'native_token' => 'BNB',
            'address' => '0xmainwallet',
            'tatum_signature_id' => 'sig-native',
            'status' => 'active',
        ]);

        $mockTatum = \Mockery::mock(TatumService::class);
        $mockTatum->shouldReceive('estimateEvmNativeFee')
            ->once()
            ->andReturn(['gas_limit' => 21000, 'gas_price' => '5']);
        $mockTatum->shouldReceive('sendNative')
            ->once()
            ->withArgs(function (string $chain, string $toAddress, string $amount, string $signatureId, array $fee, ?int $nonce) {
                $this->assertSame('BEP20', $chain);
                $this->assertSame('0xrecipient', $toAddress);
                $this->assertSame('1.250000000000000000', $amount);
                $this->assertSame('sig-native', $signatureId);
                $this->assertSame(['gas_limit' => 21000, 'gas_price' => '5'], $fee);
                $this->assertNotNull($nonce);
                return true;
            })
            ->andReturn('kms-native-1');

        $this->app->instance(TatumService::class, $mockTatum);

        $service = $this->app->make(PayoutService::class);

        $payout = $service->createPayout($merchant, [
            'currency' => 'BNB',
            'amount' => '1.25',
            'chain' => 'BEP20',
            'wallet_address' => '0xrecipient',
            'main_wallet_id' => $mainWallet->id,
        ], false);

        $this->assertSame('in_transit', $payout->fresh()->status);
        $this->assertSame('BNB', $payout->currency);
        $this->assertSame('BEP20', $payout->chain);
        $this->assertDatabaseHas('blockchain_transactions', [
            'payout_id' => $payout->id,
            'token' => 'BNB',
            'kms_tx_ref' => 'kms-native-1',
        ]);
        $this->assertSame(1, $mainWallet->fresh()->pending_payout_count);
    }

    public function test_dropped_transactions_escalate_to_manual_review(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Dropped Tx Merchant',
            'email' => 'dropped@example.com',
            'password' => bcrypt('dropped-secret'),
            'status' => 'active',
        ]);

        $payout = Payout::create([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchant->id,
            'initiated_by' => 'merchant',
            'currency' => 'BNB',
            'gross_amount' => '1.000000',
            'gas_fee' => '0',
            'net_amount' => '1.000000',
            'chain' => 'BEP20',
            'to_wallet_address' => '0xrecipient',
            'status' => 'in_transit',
        ]);

        $btx = BlockchainTransaction::create([
            'uuid' => (string) Str::uuid(),
            'payout_id' => $payout->id,
            'tx_type' => 'payout_to_merchant',
            'chain' => 'BEP20',
            'token' => 'BNB',
            'from_address' => '0xfrom',
            'to_address' => '0xto',
            'amount' => '1.000000',
            'tx_hash' => '0xdeadbeef',
            'status' => 'confirming',
            'required_confirmations' => 1,
        ]);

        $service = $this->app->make(PayoutService::class);
        $service->handleTransactionMonitoringOutcome($payout, $btx, [
            'state' => 'dropped',
            'reason' => 'Transaction was dropped from the mempool',
        ]);

        $this->assertSame('manual_review', $payout->fresh()->status);
        $this->assertContains($btx->fresh()->status, ['dropped', 'failed']);
        $this->assertSame('Transaction was dropped from the mempool', $btx->fresh()->error_message);
    }

    public function test_monitoring_failure_escalates_to_manual_review_after_repeated_polling(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Monitoring Test Merchant',
            'email' => 'monitoring@example.com',
            'password' => bcrypt('monitoring-secret'),
            'status' => 'active',
        ]);

        $payout = Payout::create([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchant->id,
            'initiated_by' => 'merchant',
            'currency' => 'BNB',
            'gross_amount' => '1.000000',
            'gas_fee' => '0',
            'net_amount' => '1.000000',
            'chain' => 'BEP20',
            'to_wallet_address' => '0xrecipient',
            'status' => 'in_transit',
        ]);

        $btx = BlockchainTransaction::create([
            'uuid' => (string) Str::uuid(),
            'payout_id' => $payout->id,
            'tx_type' => 'payout_to_merchant',
            'chain' => 'BEP20',
            'token' => 'BNB',
            'from_address' => '0xfrom',
            'to_address' => '0xto',
            'amount' => '1.000000',
            'status' => 'broadcasting',
            'required_confirmations' => 1,
            'retry_count' => 2,
        ]);

        $service = $this->app->make(PayoutService::class);
        $service->escalatePayoutMonitoringFailure(
            $payout,
            $btx,
            'Transaction lookup failed during payout confirmation polling'
        );

        $this->assertSame('manual_review', $payout->fresh()->status);
        $this->assertSame('Transaction lookup failed during payout confirmation polling', $payout->fresh()->failure_reason);
        $this->assertSame('failed', $btx->fresh()->status);
        $this->assertSame(3, $btx->fresh()->retry_count);
    }

    public function test_operator_retry_can_requeue_manual_review_payout(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Retry Test Merchant',
            'email' => 'retry@example.com',
            'password' => bcrypt('retry-secret'),
            'status' => 'active',
        ]);

        MerchantPayoutSetting::create([
            'merchant_id' => $merchant->id,
            'min_withdrawal_bnb' => '0',
            'max_withdrawal_bnb' => '100',
            'daily_limit_bnb' => '100',
        ]);

        MerchantSettlementWallet::create([
            'merchant_id' => $merchant->id,
            'bnb_available' => '5.000000000000000000',
            'bnb_locked' => '0',
            'bnb_pending' => '0',
        ]);

        $mainWallet = MainWallet::create([
            'uuid' => (string) Str::uuid(),
            'label' => 'retry-main',
            'chain' => 'BEP20',
            'native_token' => 'BNB',
            'address' => '0xretrywallet',
            'tatum_signature_id' => 'sig-retry',
            'status' => 'active',
        ]);

        $payout = Payout::create([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchant->id,
            'initiated_by' => 'merchant',
            'currency' => 'BNB',
            'gross_amount' => '1.000000',
            'gas_fee' => '0',
            'net_amount' => '1.000000',
            'chain' => 'BEP20',
            'to_wallet_address' => '0xrecipient',
            'from_main_wallet_id' => $mainWallet->id,
            'status' => 'manual_review',
            'requires_approval' => false,
            'retry_count' => 0,
            'max_retries' => 3,
            'failure_reason' => 'Transaction was dropped from the mempool',
        ]);

        $staleTx = BlockchainTransaction::create([
            'uuid' => (string) Str::uuid(),
            'payout_id' => $payout->id,
            'tx_type' => 'payout_to_merchant',
            'chain' => 'BEP20',
            'token' => 'BNB',
            'from_address' => '0xfrom',
            'to_address' => '0xto',
            'amount' => '1.000000',
            'tx_hash' => '0xdeadbeef',
            'status' => 'failed',
            'required_confirmations' => 1,
        ]);

        $mockTatum = \Mockery::mock(TatumService::class);
        $mockTatum->shouldReceive('estimateEvmNativeFee')
            ->once()
            ->andReturn(['gas_limit' => 21000, 'gas_price' => '5']);
        $mockTatum->shouldReceive('sendNative')
            ->once()
            ->withArgs(function (string $chain, string $toAddress, string $amount, string $signatureId, array $fee, ?int $nonce) {
                $this->assertSame('BEP20', $chain);
                $this->assertSame('0xrecipient', $toAddress);
                $this->assertSame('1.000000000000000000', $amount);
                $this->assertSame('sig-retry', $signatureId);
                $this->assertSame(['gas_limit' => 21000, 'gas_price' => '5'], $fee);
                $this->assertNotNull($nonce);
                return true;
            })
            ->andReturn('kms-retry-1');

        $this->app->instance(TatumService::class, $mockTatum);

        $service = $this->app->make(PayoutService::class);
        $service->retryPayoutForManualReview($payout, 7, 'Operator re-ran the payout after manual review');

        $this->assertSame('in_transit', $payout->fresh()->status);
        $this->assertSame(1, $payout->fresh()->retry_count);
        $this->assertDatabaseHas('blockchain_transactions', [
            'payout_id' => $payout->id,
            'status' => 'broadcasting',
            'kms_tx_ref' => 'kms-retry-1',
        ]);
        $this->assertSame('failed', $staleTx->fresh()->status);
    }

    public function test_process_payout_requires_approval_before_blockchain_dispatch(): void
    {
        $merchant = Merchant::create([
            'uuid' => (string) Str::uuid(),
            'account_type' => 'usdt',
            'business_name' => 'Approval Test Merchant',
            'email' => 'approval@example.com',
            'password' => bcrypt('approval-secret'),
            'status' => 'active',
        ]);

        $mainWallet = MainWallet::create([
            'uuid' => (string) Str::uuid(),
            'label' => 'approval-main',
            'chain' => 'BEP20',
            'native_token' => 'BNB',
            'address' => '0xapprovalwallet',
            'tatum_signature_id' => 'sig-approval',
            'status' => 'active',
        ]);

        $payout = Payout::create([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchant->id,
            'initiated_by' => 'merchant',
            'currency' => 'BNB',
            'gross_amount' => '1.000000',
            'gas_fee' => '0',
            'net_amount' => '1.000000',
            'chain' => 'BEP20',
            'to_wallet_address' => '0xrecipient',
            'from_main_wallet_id' => $mainWallet->id,
            'status' => 'approved',
            'requires_approval' => true,
            'approved_at' => null,
            'approved_by' => null,
        ]);

        $mockTatum = \Mockery::mock(TatumService::class);
        $this->app->instance(TatumService::class, $mockTatum);

        $service = $this->app->make(PayoutService::class);
        $service->processPayout($payout);

        $this->assertSame('failed', $payout->fresh()->status);
        $this->assertSame('Payout requires approval before blockchain dispatch.', $payout->fresh()->failure_reason);
        $this->assertDatabaseMissing('blockchain_transactions', [
            'payout_id' => $payout->id,
        ]);
    }
}
