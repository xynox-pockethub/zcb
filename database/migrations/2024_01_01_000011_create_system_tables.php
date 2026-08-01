<?php
// database/migrations/2024_01_01_000011_create_system_tables.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Tatum Webhook Events
        Schema::create('tatum_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('subscription_id', 255);
            $table->string('event_type', 100);
            $table->string('chain', 20)->nullable();
            $table->string('address', 100)->nullable();
            $table->string('tx_hash', 100)->nullable();
            $table->decimal('amount', 18, 6)->nullable();
            $table->json('raw_payload');
            $table->boolean('processed')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->text('processing_error')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('subscription_id');
            $table->index('address');
            $table->index('tx_hash');
            $table->index('processed');
        });

        // PayU Webhook Events
        Schema::create('payu_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('event_type', 100)->nullable();
            $table->string('payu_txn_id', 255)->nullable();
            $table->string('mihpayid', 255)->nullable();
            $table->string('order_id', 255)->nullable();
            $table->string('status', 50)->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->json('raw_payload');
            $table->string('ip_address', 45)->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->boolean('processed')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->text('processing_error')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_id');
            $table->index('payu_txn_id');
            $table->index('processed');
        });

        // Webhook Logs
        Schema::create('webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('event_type', 100);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('url', 500);
            $table->string('signature', 255);
            $table->json('request_body');
            $table->integer('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->enum('status', ['pending', 'success', 'failed'])->default('pending');
            $table->tinyInteger('attempt_number')->default(1);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index('merchant_id');
            $table->index('status');
            $table->index('next_retry_at');
        });

        // API Request Logs
        Schema::create('api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('api_key_id')->nullable();
            $table->string('ip_address', 45);
            $table->string('endpoint', 255);
            $table->string('method', 10);
            $table->json('request_body')->nullable();
            $table->integer('response_status')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->boolean('is_rate_limited')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->index('merchant_id');
            $table->index('ip_address');
            $table->index('created_at');
        });

        // Notification Logs
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->enum('channel', ['email', 'sms']);
            $table->string('recipient', 255);
            $table->string('event_type', 100);
            $table->string('subject', 500)->nullable();
            $table->text('body')->nullable();
            $table->enum('status', ['pending', 'sent', 'failed', 'skipped'])->default('pending');
            $table->string('provider', 50)->nullable();
            $table->string('provider_ref', 255)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('merchant_id');
            $table->index('status');
            $table->index('created_at');
        });

        // Admin Users
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 255);
            $table->string('email', 255)->unique();
            $table->string('password', 255);
            $table->boolean('two_fa_enabled')->default(true);
            $table->string('two_fa_secret', 255)->nullable();
            $table->text('recovery_codes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamps();
        });

        // Admin Audit Logs
        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->string('action', 255);
            $table->string('entity_type', 100)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45);
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('admin_id')
                  ->references('id')->on('admin_users');

            $table->index('admin_id');
            $table->index(['entity_type', 'entity_id']);
            $table->index('created_at');
        });

        // System Settings
        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value');
            $table->enum('type', ['string', 'integer', 'decimal', 'boolean', 'json'])
                  ->default('string');
            $table->text('description')->nullable();
            $table->string('group_name', 50)->default('general');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        // Seed system settings
        DB::table('system_settings')->insert([
            // ── Fees ──────────────────────────────────────────────────
            ['key' => 'default_fee_inr_gateway',
            'value' => '2.0', 'type' => 'decimal',
            'description' => 'Default platform fee % for INR gateway',
            'group_name' => 'fees'],

            ['key' => 'default_fee_usdt_gateway',
            'value' => '1.0', 'type' => 'decimal',
            'description' => 'Default platform fee % for USDT gateway',
            'group_name' => 'fees'],

            // ── Gas ───────────────────────────────────────────────────
            ['key' => 'gas_fee_multiplier',
            'value' => '5', 'type' => 'integer',
            'description' => '5x gas buffer charged to customer in USDT',
            'group_name' => 'gas'],

            ['key' => 'gas_single_hop_buffer_pct',
            'value' => '20', 'type' => 'integer',
            'description' => 'Extra % buffer on single hop gas estimate',
            'group_name' => 'gas'],

            // ── Payments ──────────────────────────────────────────────
            ['key' => 'payment_expiry_minutes',
            'value' => '30', 'type' => 'integer',
            'description' => 'Payment order validity duration in minutes',
            'group_name' => 'payments'],

            ['key' => 'underpayment_tolerance_pct',
            'value' => '0.5', 'type' => 'decimal',
            'description' => 'Allowed underpayment % before flagged partial',
            'group_name' => 'payments'],

            // ── Blockchain Confirmations ──────────────────────────────
            ['key' => 'required_confirmations_bep20',
            'value' => '15', 'type' => 'integer',
            'description' => 'Required BSC confirmations before crediting',
            'group_name' => 'blockchain'],

            ['key' => 'required_confirmations_trc20',
            'value' => '20', 'type' => 'integer',
            'description' => 'Required TRON confirmations before crediting',
            'group_name' => 'blockchain'],

            ['key' => 'required_confirmations_erc20',
            'value' => '12', 'type' => 'integer',
            'description' => 'Required ETH confirmations before crediting',
            'group_name' => 'blockchain'],

            // ── Sweep ─────────────────────────────────────────────────
            ['key' => 'sweep_threshold_usdt',
            'value' => '5', 'type' => 'decimal',
            'description' => 'Min USDT on HD address to trigger sweep',
            'group_name' => 'sweep'],

            ['key' => 'fee_sweep_frequency_hours',
            'value' => '168', 'type' => 'integer',
            'description' => 'Hours between fee sweeps (168=weekly)',
            'group_name' => 'sweep'],

            // ── Payout ────────────────────────────────────────────────
            ['key' => 'payout_approval_threshold_usdt',
            'value' => '5000', 'type' => 'decimal',
            'description' => 'USDT auto-approved below this amount',
            'group_name' => 'payout'],

            ['key' => 'payout_approval_threshold_inr',
            'value' => '100000', 'type' => 'decimal',
            'description' => 'INR auto-approved below this amount',
            'group_name' => 'payout'],

            ['key' => 'payout_retry_attempts',
            'value' => '3', 'type' => 'integer',
            'description' => 'Max payout retry attempts before failing',
            'group_name' => 'payout'],

            ['key' => 'payout_retry_delay_minutes',
            'value' => '30', 'type' => 'integer',
            'description' => 'Minutes between payout retries',
            'group_name' => 'payout'],

            ['key' => 'withdrawal_address_cooling_hours',
            'value' => '24', 'type' => 'integer',
            'description' => 'Hours before new withdrawal address can be used',
            'group_name' => 'payout'],

            // ── Exchange / Rates ──────────────────────────────────────
            ['key' => 'usdt_inr_rate_source',
            'value' => 'multi', 'type' => 'string',
            'description' => 'Rate source: coingecko|binance|wazirx|multi',
            'group_name' => 'rates'],

            ['key' => 'usdt_inr_spread_default_pct',
            'value' => '0.5', 'type' => 'decimal',
            'description' => 'Default spread % on mid rate',
            'group_name' => 'rates'],

            ['key' => 'rate_refresh_seconds',
            'value' => '1800', 'type' => 'integer',
            'description' => 'Rate refresh interval in seconds',
            'group_name' => 'rates'],

            ['key' => 'exchange_min_usdt',
            'value' => '10', 'type' => 'decimal',
            'description' => 'Minimum USDT for exchange conversion',
            'group_name' => 'exchange'],

            ['key' => 'exchange_min_inr',
            'value' => '500', 'type' => 'decimal',
            'description' => 'Minimum INR for exchange conversion',
            'group_name' => 'exchange'],

            // ── INR Gateway ───────────────────────────────────────────
            ['key' => 'inr_payment_provider',
            'value' => 'payu', 'type' => 'string',
            'description' => 'INR payment collection provider',
            'group_name' => 'inr'],

            ['key' => 'inr_payout_provider',
            'value' => 'payu', 'type' => 'string',
            'description' => 'INR payout provider for merchant bank transfers',
            'group_name' => 'inr'],

            ['key' => 'inr_min_payin',
            'value' => '100', 'type' => 'decimal',
            'description' => 'Minimum INR payment amount accepted',
            'group_name' => 'inr'],

            ['key' => 'inr_max_payin',
            'value' => '500000', 'type' => 'decimal',
            'description' => 'Maximum INR payment amount accepted',
            'group_name' => 'inr'],

            ['key' => 'inr_pool_low_alert_threshold',
            'value' => '50000', 'type' => 'decimal',
            'description' => 'Alert admin when INR pool drops below this',
            'group_name' => 'inr'],

            // ── Treasury ──────────────────────────────────────────────
            ['key' => 'treasury_low_alert_usdt',
            'value' => '1000', 'type' => 'decimal',
            'description' => 'Alert when treasury USDT drops below this per chain',
            'group_name' => 'treasury'],

            // ── KYC ───────────────────────────────────────────────────
            ['key' => 'kyc_required_for_inr',
            'value' => 'true', 'type' => 'boolean',
            'description' => 'KYC required for INR account merchants',
            'group_name' => 'kyc'],

            ['key' => 'kyc_review_sla_hours',
            'value' => '48', 'type' => 'integer',
            'description' => 'Target KYC review time in hours',
            'group_name' => 'kyc'],

            // ── Email ─────────────────────────────────────────────────
            ['key' => 'email_from_name',
            'value' => 'Payment Platform', 'type' => 'string',
            'description' => 'From name for all outgoing emails',
            'group_name' => 'email'],

            ['key' => 'email_from_address',
            'value' => 'noreply@yourdomain.com', 'type' => 'string',
            'description' => 'From address for all outgoing emails',
            'group_name' => 'email'],

            // ── Security ──────────────────────────────────────────────
            ['key' => 'api_rate_limit_per_minute',
            'value' => '100', 'type' => 'integer',
            'description' => 'Max API requests per minute per API key',
            'group_name' => 'security'],

            ['key' => 'api_timestamp_tolerance_seconds',
            'value' => '300', 'type' => 'integer',
            'description' => 'Max allowed timestamp drift for API requests',
            'group_name' => 'security'],

            ['key' => 'login_lockout_attempts',
            'value' => '5', 'type' => 'integer',
            'description' => 'Failed logins before account temporarily locked',
            'group_name' => 'security'],

            ['key' => 'login_lockout_minutes',
            'value' => '15', 'type' => 'integer',
            'description' => 'Minutes account is locked after too many failures',
            'group_name' => 'security'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        Schema::dropIfExists('admin_users');
        Schema::dropIfExists('notification_logs');
        Schema::dropIfExists('api_request_logs');
        Schema::dropIfExists('webhook_logs');
        Schema::dropIfExists('payu_webhook_events');
        Schema::dropIfExists('tatum_webhook_events');
        Schema::dropIfExists('system_settings');
    }
};