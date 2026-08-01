<?php
// database/migrations/2026_07_30_000007_add_native_coin_payout_settings.php
// Extends merchant_payout_settings for native coins

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_payout_settings', function (Blueprint $table) {
            // BNB payout limits
            $table->decimal('min_withdrawal_bnb', 36, 18)
                  ->default('0.010000000000000000')
                  ->after('daily_limit_inr');
            $table->decimal('max_withdrawal_bnb', 36, 18)
                  ->default('100.000000000000000000')
                  ->after('min_withdrawal_bnb');
            $table->decimal('daily_limit_bnb', 36, 18)
                  ->default('500.000000000000000000')
                  ->after('max_withdrawal_bnb');
            $table->decimal('auto_approve_threshold_bnb', 36, 18)
                  ->default('1.000000000000000000')
                  ->after('daily_limit_bnb');

            // TRX payout limits
            $table->decimal('min_withdrawal_trx', 18, 6)
                  ->default('10.000000')
                  ->after('auto_approve_threshold_bnb');
            $table->decimal('max_withdrawal_trx', 18, 6)
                  ->default('1000000.000000')
                  ->after('min_withdrawal_trx');
            $table->decimal('daily_limit_trx', 18, 6)
                  ->default('5000000.000000')
                  ->after('max_withdrawal_trx');
            $table->decimal('auto_approve_threshold_trx', 18, 6)
                  ->default('10000.000000')
                  ->after('daily_limit_trx');

            // ETH payout limits
            $table->decimal('min_withdrawal_eth', 36, 18)
                  ->default('0.005000000000000000')
                  ->after('auto_approve_threshold_trx');
            $table->decimal('max_withdrawal_eth', 36, 18)
                  ->default('50.000000000000000000')
                  ->after('min_withdrawal_eth');
            $table->decimal('daily_limit_eth', 36, 18)
                  ->default('200.000000000000000000')
                  ->after('max_withdrawal_eth');
            $table->decimal('auto_approve_threshold_eth', 36, 18)
                  ->default('1.000000000000000000')
                  ->after('daily_limit_eth');
        });
    }

    public function down(): void
    {
        Schema::table('merchant_payout_settings', function (Blueprint $table) {
            $table->dropColumn([
                'min_withdrawal_bnb', 'max_withdrawal_bnb',
                'daily_limit_bnb', 'auto_approve_threshold_bnb',
                'min_withdrawal_trx', 'max_withdrawal_trx',
                'daily_limit_trx', 'auto_approve_threshold_trx',
                'min_withdrawal_eth', 'max_withdrawal_eth',
                'daily_limit_eth', 'auto_approve_threshold_eth',
            ]);
        });
    }
};