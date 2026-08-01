<?php
// database/migrations/2024_01_01_000009_create_payment_tables.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Payment Orders
        Schema::create('payment_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('service_type', ['inr_gateway', 'usdt_gateway']);
            $table->string('merchant_order_id', 255);
            $table->enum('currency', ['USDT', 'INR']);
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20'])->nullable();
            $table->decimal('requested_amount', 18, 6);
            $table->decimal('gas_fee_usdt', 18, 6)->default(0);
            $table->decimal('total_pay_amount', 18, 6);
            $table->decimal('platform_fee_percentage', 5, 4);
            $table->decimal('platform_fee_amount', 18, 6);
            $table->decimal('net_merchant_amount', 18, 6);
            $table->string('deposit_address', 100)->nullable();
            $table->unsignedBigInteger('hd_address_id')->nullable();
            $table->decimal('received_amount', 18, 6)->nullable();
            $table->string('payment_tx_hash', 100)->nullable();
            $table->unsignedBigInteger('payment_block_number')->nullable();
            $table->integer('payment_confirmations')->default(0);
            $table->integer('required_confirmations')->default(12);
            $table->timestamp('payment_confirmed_at')->nullable();
            $table->enum('sweep_status', [
                'not_required', 'pending', 'gas_sent',
                'in_progress', 'completed', 'failed'
            ])->default('not_required');
            $table->string('sweep_gas_tx_hash', 100)->nullable();
            $table->string('sweep_tx_hash', 100)->nullable();
            $table->timestamp('swept_at')->nullable();
            $table->tinyInteger('sweep_retry_count')->default(0);
            $table->enum('inr_payment_method', [
                'upi', 'netbanking', 'card', 'wallet'
            ])->nullable();
            $table->string('payu_order_id', 255)->nullable();
            $table->string('payu_payment_id', 255)->nullable();
            $table->string('payu_transaction_id', 255)->nullable();
            $table->json('payu_raw_response')->nullable();
            $table->boolean('is_partial')->default(false);
            $table->decimal('partial_shortfall', 18, 6)->default(0);
            $table->enum('partial_action', ['pending_decision', 'accepted'])->nullable();
            $table->timestamp('partial_decided_at')->nullable();
            $table->string('partial_decided_by', 50)->nullable();
            $table->boolean('is_late_payment')->default(false);
            $table->enum('late_payment_action', ['credited', 'ignored'])->nullable();
            $table->unsignedBigInteger('late_payment_handled_by')->nullable();
            $table->timestamp('late_payment_handled_at')->nullable();
            $table->unsignedBigInteger('credit_queue_id')->nullable();
            $table->enum('status', [
                'created', 'awaiting_payment', 'detecting',
                'confirming', 'partial', 'confirmed',
                'sweeping', 'completed', 'expired',
                'failed', 'late_payment'
            ])->default('created');
            $table->timestamp('expires_at');
            $table->string('customer_email', 255)->nullable();
            $table->string('customer_name', 255)->nullable();
            $table->string('customer_phone', 20)->nullable();
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->string('callback_url', 500)->nullable();
            $table->enum('callback_status', [
                'pending', 'sent', 'confirmed', 'failed'
            ])->default('pending');
            $table->tinyInteger('callback_attempts')->default(0);
            $table->timestamp('last_callback_at')->nullable();
            $table->enum('created_via', [
                'api', 'merchant_panel', 'payment_page'
            ])->default('api');
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->unique(['merchant_id', 'merchant_order_id']);
            $table->index('status');
            $table->index('service_type');
            $table->index('currency');
            $table->index('deposit_address');
            $table->index('payment_tx_hash');
            $table->index('payu_order_id');
            $table->index('expires_at');
            $table->index('merchant_id');
            $table->index('created_at');
        });

        // Settlement Wallets
        Schema::create('merchant_settlement_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->decimal('usdt_available', 18, 6)->default(0);
            $table->decimal('usdt_pending', 18, 6)->default(0);
            $table->decimal('usdt_locked', 18, 6)->default(0);
            $table->decimal('inr_available', 18, 2)->default(0);
            $table->decimal('inr_pending', 18, 2)->default(0);
            $table->decimal('inr_locked', 18, 2)->default(0);
            $table->decimal('usdt_total_received', 18, 6)->default(0);
            $table->decimal('usdt_total_withdrawn', 18, 6)->default(0);
            $table->decimal('usdt_total_converted', 18, 6)->default(0);
            $table->decimal('usdt_total_fees_paid', 18, 6)->default(0);
            $table->decimal('inr_total_received', 18, 2)->default(0);
            $table->decimal('inr_total_withdrawn', 18, 2)->default(0);
            $table->decimal('inr_total_converted', 18, 2)->default(0);
            $table->decimal('inr_total_fees_paid', 18, 2)->default(0);
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');
        });

        // Settlement Wallet Ledger
        Schema::create('settlement_wallet_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('currency', ['USDT', 'INR']);
            $table->enum('entry_type', [
                'credit_payment',
                'credit_conversion_in',
                'credit_payout_reversal',
                'credit_admin_adjustment',
                'debit_platform_fee',
                'debit_gas_fee',
                'debit_conversion_out',
                'debit_conversion_fee',
                'debit_payout_lock',
                'debit_admin_adjustment'
            ]);
            $table->decimal('amount', 18, 6);
            $table->decimal('balance_before', 18, 6);
            $table->decimal('balance_after', 18, 6);
            $table->enum('reference_type', [
                'payment_order', 'payout',
                'conversion', 'credit_batch', 'admin_adjustment'
            ])->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->char('reference_uuid', 36)->nullable();
            $table->text('description')->nullable();
            $table->string('created_by', 50)->default('system');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index(['merchant_id', 'currency']);
            $table->index('entry_type');
            $table->index(['reference_type', 'reference_id']);
            $table->index('created_at');
        });

        // Payouts
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('initiated_by', ['merchant'])->default('merchant');
            $table->enum('currency', ['USDT', 'INR']);
            $table->decimal('gross_amount', 18, 6);
            $table->decimal('gas_fee', 18, 6)->default(0);
            $table->decimal('net_amount', 18, 6);
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20'])->nullable();
            $table->string('to_wallet_address', 100)->nullable();
            $table->unsignedBigInteger('withdrawal_address_id')->nullable();
            $table->unsignedBigInteger('from_main_wallet_id')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->unsignedBigInteger('conversion_id')->nullable();
            $table->enum('status', [
                'pending', 'approved', 'processing',
                'in_transit', 'completed', 'failed',
                'reversed', 'rejected'
            ])->default('pending');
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

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');
            $table->foreign('withdrawal_address_id')
                  ->references('id')->on('merchant_withdrawal_addresses');
            $table->foreign('bank_account_id')
                  ->references('id')->on('merchant_bank_accounts');
            $table->foreign('from_main_wallet_id')
                  ->references('id')->on('main_wallets');

            $table->index('merchant_id');
            $table->index('status');
            $table->index('currency');
            $table->index('created_at');
        });

        // Conversions
        Schema::create('conversions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('from_currency', ['USDT', 'INR']);
            $table->enum('to_currency', ['USDT', 'INR']);
            $table->decimal('from_amount', 18, 6);
            $table->decimal('to_amount', 18, 6);
            $table->decimal('market_mid_rate', 18, 6);
            $table->decimal('rate_offset', 10, 6)->default(0);
            $table->decimal('spread_percentage', 5, 4);
            $table->decimal('effective_rate', 18, 6);
            $table->timestamp('rate_locked_at');
            $table->string('rate_source', 50);
            $table->enum('fee_type', ['percentage', 'fixed', 'both']);
            $table->decimal('fee_percentage', 5, 4)->default(0);
            $table->decimal('fee_fixed_amount', 18, 6)->default(0);
            $table->enum('fee_currency', ['USDT', 'INR']);
            $table->decimal('fee_amount', 18, 6);
            $table->enum('fee_deduct_from', ['input', 'output']);
            $table->decimal('spread_profit_amount', 18, 6);
            $table->enum('status', [
                'pending', 'processing', 'completed', 'failed', 'reversed'
            ])->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->boolean('two_fa_verified')->default(false);
            $table->timestamp('two_fa_verified_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index('merchant_id');
            $table->index('status');
            $table->index(['from_currency', 'to_currency']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversions');
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('settlement_wallet_ledger');
        Schema::dropIfExists('merchant_settlement_wallets');
        Schema::dropIfExists('payment_orders');
    }
};