<?php
// database/migrations/2024_01_01_000008_create_blockchain_wallets_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // HD Wallet Master Keys
        Schema::create('hd_wallet_master_keys', function (Blueprint $table) {
            $table->id();
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->text('xpub');
            $table->string('tatum_signature_id', 255);
            $table->unsignedBigInteger('current_index')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('chain');
        });

        // Main Wallets
        Schema::create('main_wallets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('label', 100);
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->enum('native_token', ['BNB', 'TRX', 'ETH']);
            $table->string('address', 100);
            $table->string('tatum_signature_id', 255);
            $table->integer('assigned_merchant_count')->default(0);
            $table->integer('max_merchant_capacity')->default(200);
            $table->integer('pending_sweep_in_count')->default(0);
            $table->integer('pending_payout_count')->default(0);
            $table->decimal('cached_usdt_balance', 24, 6)->default(0);
            $table->decimal('cached_native_balance', 24, 8)->default(0);
            $table->timestamp('balance_updated_at')->nullable();
            $table->decimal('low_native_balance_alert', 18, 8)->default(0.1);
            $table->decimal('fee_sweep_threshold_usdt', 18, 6)->default(100);
            $table->enum('status', [
                'active', 'maintenance', 'draining', 'decommissioned'
            ])->default('active');
            $table->integer('priority')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique('address');
            $table->index(['chain', 'status']);
            $table->index(['chain', 'status', 'assigned_merchant_count']);
        });

        // Merchant → Main Wallet Assignment
        Schema::create('merchant_main_wallet_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->unsignedBigInteger('main_wallet_id');
            $table->timestamp('assigned_at')->useCurrent();
            $table->string('assigned_reason', 100)->default('registration');
            $table->boolean('is_active')->default(true);
            $table->timestamp('deactivated_at')->nullable();
            $table->string('deactivation_reason', 100)->nullable();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->foreign('main_wallet_id')
                  ->references('id')->on('main_wallets');

            // ONLY CHANGE: Explicit short name to avoid MySQL's 64-character limit
            $table->unique(
                ['merchant_id', 'chain', 'is_active'],
                'uq_mmwa_merchant_chain_active'
            );

            $table->index('merchant_id');
            $table->index('main_wallet_id');
        });

        // Treasury Wallets
        Schema::create('treasury_wallets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('label', 100);
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->enum('native_token', ['BNB', 'TRX', 'ETH']);
            $table->string('address', 100);
            $table->string('tatum_signature_id', 255);
            $table->decimal('cached_usdt_balance', 24, 6)->default(0);
            $table->decimal('cached_native_balance', 24, 8)->default(0);
            $table->timestamp('balance_updated_at')->nullable();
            $table->decimal('low_balance_alert_usdt', 18, 6)->default(1000);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('chain');
            $table->unique('address');
        });

        // Gas Wallets
        Schema::create('gas_wallets', function (Blueprint $table) {
            $table->id();
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->enum('native_token', ['BNB', 'TRX', 'ETH']);
            $table->string('address', 100);
            $table->string('tatum_signature_id', 255);
            $table->decimal('cached_native_balance', 24, 8)->default(0);
            $table->timestamp('balance_updated_at')->nullable();
            $table->decimal('low_balance_alert_threshold', 18, 8)->default(0.1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique('chain');
            $table->unique('address');
        });

        // HD Deposit Addresses
        Schema::create('hd_deposit_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_order_id');
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('main_wallet_id');
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->string('address', 100);
            $table->unsignedBigInteger('hd_index');
            $table->unsignedBigInteger('master_key_id');
            $table->string('tatum_subscription_id', 255)->nullable();
            $table->enum('status', [
                'active', 'swept', 'expired', 'failed'
            ])->default('active');
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->foreign('main_wallet_id')
                  ->references('id')->on('main_wallets');

            $table->foreign('master_key_id')
                  ->references('id')->on('hd_wallet_master_keys');

            $table->unique('address');
            $table->unique(['payment_order_id', 'chain']);
            $table->index('address');
            $table->index('status');
            $table->index('merchant_id');
        });

        // Nonce Tracker
        Schema::create('nonce_tracker', function (Blueprint $table) {
            $table->id();
            $table->string('wallet_address', 100);
            $table->enum('chain', ['BEP20', 'ERC20']);
            $table->unsignedBigInteger('current_nonce')->default(0);
            $table->unsignedBigInteger('last_confirmed_nonce')->default(0);
            $table->json('pending_nonces')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['wallet_address', 'chain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nonce_tracker');
        Schema::dropIfExists('hd_deposit_addresses');
        Schema::dropIfExists('gas_wallets');
        Schema::dropIfExists('treasury_wallets');
        Schema::dropIfExists('merchant_main_wallet_assignments');
        Schema::dropIfExists('main_wallets');
        Schema::dropIfExists('hd_wallet_master_keys');
    }
};