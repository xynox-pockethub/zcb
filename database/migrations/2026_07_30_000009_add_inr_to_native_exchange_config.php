<?php
// database/migrations/2026_07_30_000009_add_inr_to_native_exchange_config.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {

            // ── INR → BNB ──────────────────────────────────────
            $table->boolean('inr_to_bnb_enabled')
                  ->default(true)
                  ->after('eth_to_inr_min_amount');

            $table->decimal('inr_to_bnb_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('inr_to_bnb_enabled')
                  ->comment('INR offset on BNB price');

            $table->decimal('inr_to_bnb_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_bnb_rate_offset');

            $table->enum('inr_to_bnb_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('inr_to_bnb_spread_pct');

            $table->decimal('inr_to_bnb_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_bnb_fee_type');

            $table->decimal('inr_to_bnb_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('inr_to_bnb_fee_percentage')
                  ->comment('Fixed fee in INR');

            $table->enum('inr_to_bnb_fee_deduct_from', ['input', 'output'])
                  ->default('input')
                  ->after('inr_to_bnb_fee_fixed')
                  ->comment('Deduct fee from INR input or BNB output');

            $table->decimal('inr_to_bnb_min_amount', 18, 2)
                  ->default('500.00')
                  ->after('inr_to_bnb_fee_deduct_from')
                  ->comment('Minimum INR to convert to BNB');

            // ── INR → TRX ──────────────────────────────────────
            $table->boolean('inr_to_trx_enabled')
                  ->default(true)
                  ->after('inr_to_bnb_min_amount');

            $table->decimal('inr_to_trx_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('inr_to_trx_enabled');

            $table->decimal('inr_to_trx_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_trx_rate_offset');

            $table->enum('inr_to_trx_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('inr_to_trx_spread_pct');

            $table->decimal('inr_to_trx_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_trx_fee_type');

            $table->decimal('inr_to_trx_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('inr_to_trx_fee_percentage');

            $table->enum('inr_to_trx_fee_deduct_from', ['input', 'output'])
                  ->default('input')
                  ->after('inr_to_trx_fee_fixed');

            $table->decimal('inr_to_trx_min_amount', 18, 2)
                  ->default('500.00')
                  ->after('inr_to_trx_fee_deduct_from');

            // ── INR → ETH ──────────────────────────────────────
            $table->boolean('inr_to_eth_enabled')
                  ->default(true)
                  ->after('inr_to_trx_min_amount');

            $table->decimal('inr_to_eth_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('inr_to_eth_enabled');

            $table->decimal('inr_to_eth_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_eth_rate_offset');

            $table->enum('inr_to_eth_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('inr_to_eth_spread_pct');

            $table->decimal('inr_to_eth_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('inr_to_eth_fee_type');

            $table->decimal('inr_to_eth_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('inr_to_eth_fee_percentage');

            $table->enum('inr_to_eth_fee_deduct_from', ['input', 'output'])
                  ->default('input')
                  ->after('inr_to_eth_fee_fixed');

            $table->decimal('inr_to_eth_min_amount', 18, 2)
                  ->default('500.00')
                  ->after('inr_to_eth_fee_deduct_from');
        });

        // ── System settings for INR → native ──────────────────
        $settings = [
            [
                'key'         => 'inr_to_bnb_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for INR→BNB conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'inr_to_trx_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for INR→TRX conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'inr_to_eth_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for INR→ETH conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_inr_to_bnb',
                'value'       => '500',
                'type'        => 'decimal',
                'description' => 'Minimum INR for INR→BNB conversion',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_inr_to_trx',
                'value'       => '500',
                'type'        => 'decimal',
                'description' => 'Minimum INR for INR→TRX conversion',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_inr_to_eth',
                'value'       => '500',
                'type'        => 'decimal',
                'description' => 'Minimum INR for INR→ETH conversion',
                'group_name'  => 'exchange',
            ],
        ];

        foreach ($settings as $setting) {
            DB::table('system_settings')->insertOrIgnore($setting);
        }
    }

    public function down(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {
            $table->dropColumn([
                'inr_to_bnb_enabled', 'inr_to_bnb_rate_offset', 'inr_to_bnb_spread_pct',
                'inr_to_bnb_fee_type', 'inr_to_bnb_fee_percentage', 'inr_to_bnb_fee_fixed',
                'inr_to_bnb_fee_deduct_from', 'inr_to_bnb_min_amount',
                'inr_to_trx_enabled', 'inr_to_trx_rate_offset', 'inr_to_trx_spread_pct',
                'inr_to_trx_fee_type', 'inr_to_trx_fee_percentage', 'inr_to_trx_fee_fixed',
                'inr_to_trx_fee_deduct_from', 'inr_to_trx_min_amount',
                'inr_to_eth_enabled', 'inr_to_eth_rate_offset', 'inr_to_eth_spread_pct',
                'inr_to_eth_fee_type', 'inr_to_eth_fee_percentage', 'inr_to_eth_fee_fixed',
                'inr_to_eth_fee_deduct_from', 'inr_to_eth_min_amount',
            ]);
        });

        DB::table('system_settings')
            ->whereIn('key', [
                'inr_to_bnb_spread_default_pct', 'inr_to_trx_spread_default_pct',
                'inr_to_eth_spread_default_pct', 'exchange_min_inr_to_bnb',
                'exchange_min_inr_to_trx', 'exchange_min_inr_to_eth',
            ])->delete();
    }
};