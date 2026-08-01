<?php
// database/migrations/2024_01_01_000004_create_merchant_settings_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bank Accounts
        Schema::create('merchant_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('label', 100)->nullable();
            $table->string('account_holder_name', 255);
            $table->string('account_number_encrypted', 500);
            $table->string('account_number_masked', 20);
            $table->string('ifsc_code', 20);
            $table->string('bank_name', 255);
            $table->string('branch_name', 255)->nullable();
            $table->enum('account_type', ['savings', 'current', 'od'])
                  ->default('current');
            $table->boolean('is_verified')->default(false);
            $table->enum('verification_method', ['penny_drop', 'manual'])->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->string('penny_drop_reference', 255)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('merchant_id');
            $table->index(['merchant_id', 'is_primary']);
        });

        // Withdrawal Addresses
        Schema::create('merchant_withdrawal_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('chain', ['BEP20', 'TRC20', 'ERC20']);
            $table->string('address', 100);
            $table->string('label', 100)->nullable();
            $table->boolean('is_verified')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('available_after')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->unique(['merchant_id', 'chain', 'address']);
            $table->index('merchant_id');
            $table->index('chain');
        });

        // Notification Preferences — EMAIL ONLY
        Schema::create('merchant_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->boolean('email_payment_received')->default(true);
            $table->boolean('email_settlement_credited')->default(true);
            $table->boolean('email_payout_completed')->default(true);
            $table->boolean('email_payout_failed')->default(true);
            $table->boolean('email_conversion_completed')->default(true);
            $table->boolean('email_kyc_update')->default(true);
            $table->boolean('email_security_alert')->default(true);
            $table->boolean('email_low_balance')->default(false);
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');
        });

        // Payout Settings
        Schema::create('merchant_payout_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->decimal('auto_approve_threshold_usdt', 18, 6)->default(5000);
            $table->decimal('auto_approve_threshold_inr', 18, 2)->default(100000);
            $table->decimal('min_withdrawal_usdt', 18, 6)->default(10);
            $table->decimal('min_withdrawal_inr', 18, 2)->default(500);
            $table->decimal('max_withdrawal_usdt', 18, 6)->default(50000);
            $table->decimal('max_withdrawal_inr', 18, 2)->default(1000000);
            $table->decimal('daily_limit_usdt', 18, 6)->default(100000);
            $table->decimal('daily_limit_inr', 18, 2)->default(2000000);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');
        });

        // Exchange Config
        Schema::create('merchant_exchange_config', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->boolean('usdt_to_inr_enabled')->default(true);
            $table->decimal('usdt_to_inr_rate_offset', 10, 6)->default(0);
            $table->decimal('usdt_to_inr_spread_pct', 5, 4)->default(0.5000);
            $table->enum('usdt_to_inr_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage');
            $table->decimal('usdt_to_inr_fee_percentage', 5, 4)->default(0.5000);
            $table->decimal('usdt_to_inr_fee_fixed', 18, 6)->default(0);
            $table->enum('usdt_to_inr_fee_deduct_from', ['input', 'output'])
                  ->default('output');
            $table->decimal('usdt_to_inr_min_amount', 18, 6)->default(10);
            $table->boolean('inr_to_usdt_enabled')->default(true);
            $table->decimal('inr_to_usdt_rate_offset', 10, 6)->default(0);
            $table->decimal('inr_to_usdt_spread_pct', 5, 4)->default(0.5000);
            $table->enum('inr_to_usdt_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage');
            $table->decimal('inr_to_usdt_fee_percentage', 5, 4)->default(0.5000);
            $table->decimal('inr_to_usdt_fee_fixed', 18, 6)->default(0);
            $table->enum('inr_to_usdt_fee_deduct_from', ['input', 'output'])
                  ->default('output');
            $table->decimal('inr_to_usdt_min_amount', 18, 2)->default(500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_exchange_config');
        Schema::dropIfExists('merchant_payout_settings');
        Schema::dropIfExists('merchant_notification_preferences');
        Schema::dropIfExists('merchant_withdrawal_addresses');
        Schema::dropIfExists('merchant_bank_accounts');
    }
};