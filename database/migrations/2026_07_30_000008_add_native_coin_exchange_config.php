<?php
// database/migrations/2026_07_30_000008_add_native_coin_exchange_config.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {

            // ── BNB → INR ─────────────────────────────────────
            $table->boolean('bnb_to_inr_enabled')
                  ->default(true)
                  ->after('inr_to_usdt_min_amount');

            $table->decimal('bnb_to_inr_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('bnb_to_inr_enabled')
                  ->comment('Offset applied to BNB USD price before INR conversion');

            $table->decimal('bnb_to_inr_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('bnb_to_inr_rate_offset');

            $table->enum('bnb_to_inr_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('bnb_to_inr_spread_pct');

            $table->decimal('bnb_to_inr_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('bnb_to_inr_fee_type');

            $table->decimal('bnb_to_inr_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('bnb_to_inr_fee_percentage')
                  ->comment('Fixed fee in INR');

            $table->enum('bnb_to_inr_fee_deduct_from', ['input', 'output'])
                  ->default('output')
                  ->after('bnb_to_inr_fee_fixed');

            $table->decimal('bnb_to_inr_min_amount', 36, 18)
                  ->default('0.010000000000000000')
                  ->after('bnb_to_inr_fee_deduct_from')
                  ->comment('Minimum BNB amount for conversion');

            // ── TRX → INR ─────────────────────────────────────
            $table->boolean('trx_to_inr_enabled')
                  ->default(true)
                  ->after('bnb_to_inr_min_amount');

            $table->decimal('trx_to_inr_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('trx_to_inr_enabled');

            $table->decimal('trx_to_inr_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('trx_to_inr_rate_offset');

            $table->enum('trx_to_inr_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('trx_to_inr_spread_pct');

            $table->decimal('trx_to_inr_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('trx_to_inr_fee_type');

            $table->decimal('trx_to_inr_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('trx_to_inr_fee_percentage');

            $table->enum('trx_to_inr_fee_deduct_from', ['input', 'output'])
                  ->default('output')
                  ->after('trx_to_inr_fee_fixed');

            $table->decimal('trx_to_inr_min_amount', 18, 6)
                  ->default('10.000000')
                  ->after('trx_to_inr_fee_deduct_from');

            // ── ETH → INR ─────────────────────────────────────
            $table->boolean('eth_to_inr_enabled')
                  ->default(true)
                  ->after('trx_to_inr_min_amount');

            $table->decimal('eth_to_inr_rate_offset', 10, 6)
                  ->default('0.000000')
                  ->after('eth_to_inr_enabled');

            $table->decimal('eth_to_inr_spread_pct', 5, 4)
                  ->default('0.5000')
                  ->after('eth_to_inr_rate_offset');

            $table->enum('eth_to_inr_fee_type', ['percentage', 'fixed', 'both'])
                  ->default('percentage')
                  ->after('eth_to_inr_spread_pct');

            $table->decimal('eth_to_inr_fee_percentage', 5, 4)
                  ->default('0.5000')
                  ->after('eth_to_inr_fee_type');

            $table->decimal('eth_to_inr_fee_fixed', 18, 2)
                  ->default('0.00')
                  ->after('eth_to_inr_fee_percentage');

            $table->enum('eth_to_inr_fee_deduct_from', ['input', 'output'])
                  ->default('output')
                  ->after('eth_to_inr_fee_fixed');

            $table->decimal('eth_to_inr_min_amount', 36, 18)
                  ->default('0.005000000000000000')
                  ->after('eth_to_inr_fee_deduct_from');
        });

        // ── Add system settings for native coin exchange ───────
        $settings = [
            [
                'key'         => 'bnb_to_inr_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for BNB→INR conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'trx_to_inr_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for TRX→INR conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'eth_to_inr_spread_default_pct',
                'value'       => '0.5',
                'type'        => 'decimal',
                'description' => 'Default spread % for ETH→INR conversions',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_bnb',
                'value'       => '0.01',
                'type'        => 'decimal',
                'description' => 'Minimum BNB for exchange conversion',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_trx',
                'value'       => '10',
                'type'        => 'decimal',
                'description' => 'Minimum TRX for exchange conversion',
                'group_name'  => 'exchange',
            ],
            [
                'key'         => 'exchange_min_eth',
                'value'       => '0.005',
                'type'        => 'decimal',
                'description' => 'Minimum ETH for exchange conversion',
                'group_name'  => 'exchange',
            ],
        ];

        foreach ($settings as $setting) {
            \Illuminate\Support\Facades\DB::table('system_settings')
                ->insertOrIgnore($setting);
        }
    }

    public function down(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {
            $table->dropColumn([
                'bnb_to_inr_enabled', 'bnb_to_inr_rate_offset',
                'bnb_to_inr_spread_pct', 'bnb_to_inr_fee_type',
                'bnb_to_inr_fee_percentage', 'bnb_to_inr_fee_fixed',
                'bnb_to_inr_fee_deduct_from', 'bnb_to_inr_min_amount',
                'trx_to_inr_enabled', 'trx_to_inr_rate_offset',
                'trx_to_inr_spread_pct', 'trx_to_inr_fee_type',
                'trx_to_inr_fee_percentage', 'trx_to_inr_fee_fixed',
                'trx_to_inr_fee_deduct_from', 'trx_to_inr_min_amount',
                'eth_to_inr_enabled', 'eth_to_inr_rate_offset',
                'eth_to_inr_spread_pct', 'eth_to_inr_fee_type',
                'eth_to_inr_fee_percentage', 'eth_to_inr_fee_fixed',
                'eth_to_inr_fee_deduct_from', 'eth_to_inr_min_amount',
            ]);
        });

        $keys = [
            'bnb_to_inr_spread_default_pct',
            'trx_to_inr_spread_default_pct',
            'eth_to_inr_spread_default_pct',
            'exchange_min_bnb',
            'exchange_min_trx',
            'exchange_min_eth',
        ];
        \Illuminate\Support\Facades\DB::table('system_settings')
            ->whereIn('key', $keys)->delete();
    }
};