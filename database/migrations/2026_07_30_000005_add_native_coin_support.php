<?php
// database/migrations/2026_07_30_000005_add_native_coin_support.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            if (!Schema::hasColumn('merchant_settlement_wallets', 'bnb_available')) {
                Schema::table('merchant_settlement_wallets', function (Blueprint $table) {
                    $table->decimal('bnb_available', 36, 18)->default('0.000000000000000000');
                    $table->decimal('bnb_pending', 36, 18)->default('0.000000000000000000');
                    $table->decimal('bnb_locked', 36, 18)->default('0.000000000000000000');
                    $table->decimal('bnb_total_received', 36, 18)->default('0.000000000000000000');
                    $table->decimal('bnb_total_withdrawn', 36, 18)->default('0.000000000000000000');
                    $table->decimal('bnb_total_fees_paid', 36, 18)->default('0.000000000000000000');
                    $table->decimal('trx_available', 18, 6)->default('0.000000');
                    $table->decimal('trx_pending', 18, 6)->default('0.000000');
                    $table->decimal('trx_locked', 18, 6)->default('0.000000');
                    $table->decimal('trx_total_received', 18, 6)->default('0.000000');
                    $table->decimal('trx_total_withdrawn', 18, 6)->default('0.000000');
                    $table->decimal('trx_total_fees_paid', 18, 6)->default('0.000000');
                    $table->decimal('eth_available', 36, 18)->default('0.000000000000000000');
                    $table->decimal('eth_pending', 36, 18)->default('0.000000000000000000');
                    $table->decimal('eth_locked', 36, 18)->default('0.000000000000000000');
                    $table->decimal('eth_total_received', 36, 18)->default('0.000000000000000000');
                    $table->decimal('eth_total_withdrawn', 36, 18)->default('0.000000000000000000');
                    $table->decimal('eth_total_fees_paid', 36, 18)->default('0.000000000000000000');
                });
            }

            if (!Schema::hasColumn('main_wallets', 'cached_bnb_balance')) {
                Schema::table('main_wallets', function (Blueprint $table) {
                    $table->decimal('cached_bnb_balance', 36, 18)->default('0.000000000000000000');
                    $table->decimal('cached_trx_balance', 18, 6)->default('0.000000');
                    $table->decimal('cached_eth_balance', 36, 18)->default('0.000000000000000000');
                });
            }

            return;
        }

        // Native-coin schema extensions use MySQL MODIFY COLUMN/ENUM syntax.
        if ($driver !== 'mysql') {
            return;
        }

        // ── payment_orders.currency: extend to native coins ───
        DB::statement("
            ALTER TABLE payment_orders
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── payment_orders: add native coin specific fields ───
        Schema::table('payment_orders', function (Blueprint $table) {
            // Track which token type this is
            $table->enum('token_type', ['stablecoin', 'native_coin'])
                  ->default('stablecoin')
                  ->after('currency')
                  ->comment('stablecoin=USDT/INR, native_coin=BNB/TRX/ETH');

            // Native coin amounts need 18 decimal places (ETH/BNB)
            // We store as string in the DB to avoid precision loss
            // But for DB: use decimal(36,18) to handle all cases
            $table->decimal('native_amount', 36, 18)
                  ->nullable()
                  ->after('token_type')
                  ->comment('For native coins: amount in native decimals');

            // USD equivalent at time of payment (for reporting)
            $table->decimal('usd_equivalent', 18, 6)
                  ->nullable()
                  ->after('native_amount')
                  ->comment('USD value at time of confirmation');

            // USDT equivalent for fee calculation
            $table->decimal('usdt_equivalent', 18, 6)
                  ->nullable()
                  ->after('usd_equivalent')
                  ->comment('USDT equivalent for settlement');

            // Index for token_type queries
            $table->index('token_type', 'payment_orders_token_type_index');
        });

        // ── merchant_settlement_wallets: add native coin columns
        Schema::table('merchant_settlement_wallets', function (Blueprint $table) {
            // BNB columns (18 decimals)
            $table->decimal('bnb_available', 36, 18)->default('0.000000000000000000')->after('inr_total_fees_paid');
            $table->decimal('bnb_pending', 36, 18)->default('0.000000000000000000')->after('bnb_available');
            $table->decimal('bnb_locked', 36, 18)->default('0.000000000000000000')->after('bnb_pending');
            $table->decimal('bnb_total_received', 36, 18)->default('0.000000000000000000')->after('bnb_locked');
            $table->decimal('bnb_total_withdrawn', 36, 18)->default('0.000000000000000000')->after('bnb_total_received');
            $table->decimal('bnb_total_fees_paid', 36, 18)->default('0.000000000000000000')->after('bnb_total_withdrawn');

            // TRX columns (6 decimals)
            $table->decimal('trx_available', 18, 6)->default('0.000000')->after('bnb_total_fees_paid');
            $table->decimal('trx_pending', 18, 6)->default('0.000000')->after('trx_available');
            $table->decimal('trx_locked', 18, 6)->default('0.000000')->after('trx_pending');
            $table->decimal('trx_total_received', 18, 6)->default('0.000000')->after('trx_locked');
            $table->decimal('trx_total_withdrawn', 18, 6)->default('0.000000')->after('trx_total_received');
            $table->decimal('trx_total_fees_paid', 18, 6)->default('0.000000')->after('trx_total_withdrawn');

            // ETH columns (18 decimals)
            $table->decimal('eth_available', 36, 18)->default('0.000000000000000000')->after('trx_total_fees_paid');
            $table->decimal('eth_pending', 36, 18)->default('0.000000000000000000')->after('eth_available');
            $table->decimal('eth_locked', 36, 18)->default('0.000000000000000000')->after('eth_pending');
            $table->decimal('eth_total_received', 36, 18)->default('0.000000000000000000')->after('eth_locked');
            $table->decimal('eth_total_withdrawn', 36, 18)->default('0.000000000000000000')->after('eth_total_received');
            $table->decimal('eth_total_fees_paid', 36, 18)->default('0.000000000000000000')->after('eth_total_withdrawn');
        });

        // ── fee_ledger: extend fee_type for native coins ──────
        DB::statement("
            ALTER TABLE fee_ledger
            MODIFY COLUMN fee_type
            ENUM(
                'customer_gas_fee',
                'merchant_platform_fee',
                'conversion_fee_usdt',
                'conversion_fee_inr',
                'conversion_spread_profit',
                'native_coin_platform_fee'
            ) NOT NULL
        ");

        // ── fee_ledger: extend currency for native coins ──────
        DB::statement("
            ALTER TABLE fee_ledger
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── platform_profit_tracker: extend currency ──────────
        DB::statement("
            ALTER TABLE platform_profit_tracker
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── platform_profit_tracker: extend profit_type ───────
        DB::statement("
            ALTER TABLE platform_profit_tracker
            MODIFY COLUMN profit_type
            ENUM(
                'customer_gas_fee',
                'merchant_platform_fee',
                'conversion_fee',
                'conversion_spread',
                'native_coin_platform_fee'
            ) NOT NULL
        ");

        // ── settlement_wallet_ledger: extend currency ─────────
        DB::statement("
            ALTER TABLE settlement_wallet_ledger
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── conversions: extend currency fields ───────────────
        // Native coins can be converted to USDT/INR
        DB::statement("
            ALTER TABLE conversions
            MODIFY COLUMN from_currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");
        DB::statement("
            ALTER TABLE conversions
            MODIFY COLUMN to_currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");
        DB::statement("
            ALTER TABLE conversions
            MODIFY COLUMN fee_currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── payouts: extend currency for native coins ─────────
        DB::statement("
            ALTER TABLE payouts
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── credit_queue: extend currency ─────────────────────
        DB::statement("
            ALTER TABLE credit_queue
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── credit_batches: extend currency ───────────────────
        DB::statement("
            ALTER TABLE credit_batches
            MODIFY COLUMN currency
            ENUM('USDT','INR','BNB','TRX','ETH') NOT NULL
        ");

        // ── Add native token subscription type to tatum_webhook_events
        Schema::table('tatum_webhook_events', function (Blueprint $table) {
            $table->string('token_type', 20)
                  ->nullable()
                  ->after('chain')
                  ->comment('USDT, BNB, TRX, ETH — what token triggered this event');
        });

        // ── gas_fee_tracker: already handles native tokens ✅ ──
        // single_hop_cost_native, five_x_cost_native already exist

        // ── main_wallets: add native coin cached balances ─────
        Schema::table('main_wallets', function (Blueprint $table) {
            $table->decimal('cached_bnb_balance', 36, 18)
                  ->default('0.000000000000000000')
                  ->after('cached_native_balance');
            $table->decimal('cached_trx_balance', 18, 6)
                  ->default('0.000000')
                  ->after('cached_bnb_balance');
            $table->decimal('cached_eth_balance', 36, 18)
                  ->default('0.000000000000000000')
                  ->after('cached_trx_balance');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Revert payment_orders
        DB::statement("
            ALTER TABLE payment_orders
            MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL
        ");

        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropIndex('payment_orders_token_type_index');
            $table->dropColumn(['token_type', 'native_amount', 'usd_equivalent', 'usdt_equivalent']);
        });

        // Revert merchant_settlement_wallets
        Schema::table('merchant_settlement_wallets', function (Blueprint $table) {
            $table->dropColumn([
                'bnb_available', 'bnb_pending', 'bnb_locked',
                'bnb_total_received', 'bnb_total_withdrawn', 'bnb_total_fees_paid',
                'trx_available', 'trx_pending', 'trx_locked',
                'trx_total_received', 'trx_total_withdrawn', 'trx_total_fees_paid',
                'eth_available', 'eth_pending', 'eth_locked',
                'eth_total_received', 'eth_total_withdrawn', 'eth_total_fees_paid',
            ]);
        });

        // Revert ENUMs
        DB::statement("ALTER TABLE fee_ledger MODIFY COLUMN fee_type ENUM('customer_gas_fee','merchant_platform_fee','conversion_fee_usdt','conversion_fee_inr','conversion_spread_profit') NOT NULL");
        DB::statement("ALTER TABLE fee_ledger MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE platform_profit_tracker MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE platform_profit_tracker MODIFY COLUMN profit_type ENUM('customer_gas_fee','merchant_platform_fee','conversion_fee','conversion_spread') NOT NULL");
        DB::statement("ALTER TABLE settlement_wallet_ledger MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE conversions MODIFY COLUMN from_currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE conversions MODIFY COLUMN to_currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE conversions MODIFY COLUMN fee_currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE payouts MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE credit_queue MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");
        DB::statement("ALTER TABLE credit_batches MODIFY COLUMN currency ENUM('USDT','INR') NOT NULL");

        Schema::table('tatum_webhook_events', function (Blueprint $table) {
            $table->dropColumn('token_type');
        });

        Schema::table('main_wallets', function (Blueprint $table) {
            $table->dropColumn(['cached_bnb_balance', 'cached_trx_balance', 'cached_eth_balance']);
        });
    }
};