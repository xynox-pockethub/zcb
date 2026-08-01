<?php
// database/migrations/2024_01_01_000010_create_financial_tables.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Gas Fee Tracker
        Schema::create('gas_fee_tracker', function (Blueprint $table) {
            $table->id();
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->enum('native_token', ['BNB', 'TRX', 'ETH']);
            $table->decimal('native_token_price_usd', 18, 6);
            $table->decimal('gas_price_gwei', 12, 4)->nullable();
            $table->integer('gas_limit_usdt_transfer')->default(65000);
            $table->integer('energy_required')->nullable();
            $table->integer('bandwidth_required')->nullable();
            $table->decimal('trx_per_energy', 12, 8)->nullable();
            $table->decimal('single_hop_cost_native', 18, 8);
            $table->decimal('single_hop_cost_usdt', 18, 6);
            $table->decimal('five_x_cost_native', 18, 8);
            $table->decimal('five_x_cost_usdt', 18, 6);
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('chain');
        });

        // Conversion Rates
        Schema::create('conversion_rates', function (Blueprint $table) {
            $table->id();
            $table->string('pair', 20)->default('USDT_INR');
            $table->decimal('mid_rate', 18, 6);
            $table->decimal('buy_rate', 18, 6);
            $table->decimal('sell_rate', 18, 6);
            $table->decimal('spread_percentage', 5, 4);
            $table->enum('source', [
                'coingecko', 'binance', 'wazirx', 'multi', 'manual'
            ]);
            $table->boolean('is_active')->default(true);
            $table->timestamp('valid_from');
            $table->timestamp('valid_until')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['pair', 'is_active']);
            $table->index('valid_from');
        });

        // Fee Configurations
        Schema::create('fee_configurations', function (Blueprint $table) {
            $table->id();
            $table->enum('flow_type', ['inr_gateway', 'usdt_gateway']);
            $table->decimal('platform_fee_percentage', 5, 4);
            $table->decimal('min_platform_fee', 18, 6)->default(0);
            $table->decimal('max_platform_fee', 18, 6)->default(0);
            $table->integer('gas_fee_multiplier')->default(5);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('flow_type');
        });

        DB::table('fee_configurations')->insert([
            ['flow_type' => 'inr_gateway',  'platform_fee_percentage' => 2.0000, 'gas_fee_multiplier' => 0],
            ['flow_type' => 'usdt_gateway', 'platform_fee_percentage' => 1.0000, 'gas_fee_multiplier' => 5],
        ]);

        // Fee Ledger
        Schema::create('fee_ledger', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('fee_type', [
                'customer_gas_fee',
                'merchant_platform_fee',
                'conversion_fee_usdt',
                'conversion_fee_inr',
                'conversion_spread_profit'
            ]);
            $table->enum('currency', ['USDT', 'INR']);
            $table->decimal('amount', 18, 6);
            $table->enum('reference_type', ['payment_order', 'conversion']);
            $table->unsignedBigInteger('reference_id');
            $table->unsignedBigInteger('merchant_id');
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20'])->nullable();
            $table->unsignedBigInteger('main_wallet_id')->nullable();
            $table->boolean('swept_to_treasury')->default(false);
            $table->timestamp('swept_at')->nullable();
            $table->unsignedBigInteger('sweep_batch_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index('fee_type');
            $table->index('currency');
            $table->index('swept_to_treasury');
            $table->index(['reference_type', 'reference_id']);
            $table->index('merchant_id');
            $table->index('main_wallet_id');
            $table->index('created_at');
        });

        // Treasury Sweep Batches
        Schema::create('treasury_sweep_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->unsignedBigInteger('from_main_wallet_id');
            $table->unsignedBigInteger('to_treasury_wallet_id');
            $table->decimal('total_fees_usdt', 18, 6);
            $table->integer('fee_entry_count');
            $table->decimal('customer_gas_fees', 18, 6)->default(0);
            $table->decimal('merchant_platform_fees', 18, 6)->default(0);
            $table->decimal('conversion_fees_usdt', 18, 6)->default(0);
            $table->string('tx_hash', 100)->nullable();
            $table->enum('status', [
                'pending', 'broadcasting', 'confirming', 'completed', 'failed'
            ])->default('pending');
            $table->text('error_message')->nullable();
            $table->tinyInteger('retry_count')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->foreign('from_main_wallet_id')
                  ->references('id')->on('main_wallets');
            $table->foreign('to_treasury_wallet_id')
                  ->references('id')->on('treasury_wallets');

            $table->index('chain');
            $table->index('status');
        });

        // Treasury Ledger
        Schema::create('treasury_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('treasury_wallet_id');
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->enum('entry_type', [
                'credit_fee_sweep',
                'credit_admin_topup',
                'debit_inr_to_usdt_payout'
            ]);
            $table->decimal('amount', 18, 6);
            $table->decimal('balance_before', 18, 6);
            $table->decimal('balance_after', 18, 6);
            $table->enum('reference_type', [
                'treasury_sweep_batch', 'payout', 'admin'
            ])->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('tx_hash', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('created_by', 50)->default('system');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('treasury_wallet_id')
                  ->references('id')->on('treasury_wallets');

            $table->index('treasury_wallet_id');
            $table->index('entry_type');
            $table->index('created_at');
        });

        // INR Pool
        Schema::create('inr_pool', function (Blueprint $table) {
            $table->id();
            $table->decimal('available_balance', 18, 2)->default(0);
            $table->decimal('reserved_balance', 18, 2)->default(0);
            $table->decimal('total_credited', 18, 2)->default(0);
            $table->decimal('total_debited', 18, 2)->default(0);
            $table->decimal('low_balance_alert', 18, 2)->default(50000);
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        DB::table('inr_pool')->insert(['available_balance' => 0]);

        // INR Pool Ledger
        Schema::create('inr_pool_ledger', function (Blueprint $table) {
            $table->id();
            $table->enum('entry_type', [
                'credit_inr_payment',
                'credit_admin_topup',
                'credit_conversion_fee_inr',
                'credit_inr_to_usdt_conv',
                'debit_inr_payout',
                'debit_usdt_to_inr_payout'
            ]);
            $table->decimal('amount', 18, 2);
            $table->decimal('balance_before', 18, 2);
            $table->decimal('balance_after', 18, 2);
            $table->enum('reference_type', [
                'payment_order', 'payout', 'conversion', 'admin'
            ])->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->text('description')->nullable();
            $table->string('created_by', 50)->default('system');
            $table->timestamp('created_at')->useCurrent();

            $table->index('entry_type');
            $table->index(['reference_type', 'reference_id']);
            $table->index('merchant_id');
            $table->index('created_at');
        });

        // Platform Profit Tracker
        Schema::create('platform_profit_tracker', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('service_type', [
                'inr_gateway', 'usdt_gateway', 'exchange'
            ]);
            $table->enum('profit_type', [
                'customer_gas_fee',
                'merchant_platform_fee',
                'conversion_fee',
                'conversion_spread'
            ]);
            $table->enum('currency', ['USDT', 'INR']);
            $table->decimal('amount', 18, 6);
            $table->unsignedBigInteger('merchant_id');
            $table->enum('reference_type', ['payment_order', 'conversion']);
            $table->unsignedBigInteger('reference_id');
            $table->enum('physical_location', [
                'main_wallet', 'treasury_wallet', 'inr_pool'
            ]);
            $table->unsignedBigInteger('main_wallet_id')->nullable();
            $table->unsignedBigInteger('treasury_wallet_id')->nullable();
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20'])->nullable();
            $table->boolean('swept_to_treasury')->default(false);
            $table->timestamp('swept_at')->nullable();
            $table->unsignedBigInteger('sweep_batch_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index('service_type');
            $table->index('profit_type');
            $table->index('currency');
            $table->index('merchant_id');
            $table->index('swept_to_treasury');
            $table->index(['reference_type', 'reference_id']);
            $table->index('created_at');
        });

        // Blockchain Transactions
        Schema::create('blockchain_transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('payment_order_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('conversion_id')->nullable();
            $table->unsignedBigInteger('treasury_sweep_batch_id')->nullable();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->enum('tx_type', [
                'customer_payment',
                'gas_to_hd_address',
                'sweep_hd_to_main',
                'sweep_fees_to_treasury',
                'payout_to_merchant',
                'conversion_payout_usdt',
                'gas_wallet_topup'
            ]);
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->string('token', 10)->default('USDT');
            $table->string('from_address', 100);
            $table->string('to_address', 100);
            $table->decimal('amount', 18, 8);
            $table->decimal('gas_cost_native', 18, 8)->nullable();
            $table->decimal('gas_cost_usdt', 18, 6)->nullable();
            $table->string('tx_hash', 100)->nullable();
            $table->unsignedBigInteger('block_number')->nullable();
            $table->integer('confirmations')->default(0);
            $table->integer('required_confirmations')->default(12);
            $table->enum('status', [
                'pending', 'broadcasting', 'confirming', 'confirmed', 'failed'
            ])->default('pending');
            $table->text('error_message')->nullable();
            $table->tinyInteger('retry_count')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index('tx_hash');
            $table->index('tx_type');
            $table->index('status');
            $table->index('payment_order_id');
            $table->index('payout_id');
            $table->index('from_address');
            $table->index('to_address');
            $table->index('chain');
        });

        // INR Transactions
        Schema::create('inr_transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('payment_order_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('tx_type', ['payin', 'payout']);
            $table->string('payu_order_id', 255)->nullable();
            $table->string('payu_payment_id', 255)->nullable();
            $table->string('payu_transaction_id', 255)->nullable();
            $table->string('payu_transfer_id', 255)->nullable();
            $table->json('payu_raw_response')->nullable();
            $table->decimal('amount', 18, 2);
            $table->decimal('gateway_fee', 18, 2)->default(0);
            $table->decimal('gst_on_fee', 18, 2)->default(0);
            $table->decimal('net_amount', 18, 2);
            $table->enum('payment_method', [
                'upi', 'netbanking', 'card', 'wallet'
            ])->nullable();
            $table->string('upi_id', 255)->nullable();
            $table->string('bank_reference', 255)->nullable();
            $table->string('card_last_four', 4)->nullable();
            $table->string('card_network', 20)->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->enum('status', [
                'created', 'pending', 'processing',
                'completed', 'failed', 'cancelled'
            ])->default('created');
            $table->text('failure_reason')->nullable();
            $table->tinyInteger('retry_count')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');
            $table->foreign('bank_account_id')
                  ->references('id')->on('merchant_bank_accounts');

            $table->index('payu_order_id');
            $table->index('payu_payment_id');
            $table->index(['tx_type', 'status']);
            $table->index('merchant_id');
            $table->index('payment_order_id');
            $table->index('payout_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inr_transactions');
        Schema::dropIfExists('blockchain_transactions');
        Schema::dropIfExists('platform_profit_tracker');
        Schema::dropIfExists('inr_pool_ledger');
        Schema::dropIfExists('inr_pool');
        Schema::dropIfExists('treasury_ledger');
        Schema::dropIfExists('treasury_sweep_batches');
        Schema::dropIfExists('fee_ledger');
        Schema::dropIfExists('fee_configurations');
        Schema::dropIfExists('conversion_rates');
        Schema::dropIfExists('gas_fee_tracker');
    }
};