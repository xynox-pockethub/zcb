<?php
// database/migrations/2026_07_30_000006_add_native_coin_system_settings.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $settings = [
            // Native coin confirmation requirements
            [
                'key'         => 'required_confirmations_bnb',
                'value'       => '15',
                'type'        => 'integer',
                'description' => 'Required BSC confirmations for BNB payments',
                'group_name'  => 'blockchain',
            ],
            [
                'key'         => 'required_confirmations_trx',
                'value'       => '20',
                'type'        => 'integer',
                'description' => 'Required TRON confirmations for TRX payments',
                'group_name'  => 'blockchain',
            ],
            [
                'key'         => 'required_confirmations_eth',
                'value'       => '12',
                'type'        => 'integer',
                'description' => 'Required ETH confirmations for ETH payments',
                'group_name'  => 'blockchain',
            ],

            // Native coin sweep thresholds (in native units)
            [
                'key'         => 'sweep_threshold_bnb',
                'value'       => '0.01',
                'type'        => 'decimal',
                'description' => 'Minimum BNB on HD address to trigger sweep',
                'group_name'  => 'sweep',
            ],
            [
                'key'         => 'sweep_threshold_trx',
                'value'       => '10',
                'type'        => 'decimal',
                'description' => 'Minimum TRX on HD address to trigger sweep',
                'group_name'  => 'sweep',
            ],
            [
                'key'         => 'sweep_threshold_eth',
                'value'       => '0.005',
                'type'        => 'decimal',
                'description' => 'Minimum ETH on HD address to trigger sweep',
                'group_name'  => 'sweep',
            ],

            // Gas reserve for native coin sweeps (keep this on HD address)
            // For native coins, we sweep everything MINUS a small gas reserve
            [
                'key'         => 'native_sweep_gas_reserve_bnb',
                'value'       => '0.001',
                'type'        => 'decimal',
                'description' => 'BNB to keep on HD address for sweep gas',
                'group_name'  => 'sweep',
            ],
            [
                'key'         => 'native_sweep_gas_reserve_trx',
                'value'       => '2',
                'type'        => 'decimal',
                'description' => 'TRX to keep on HD address for sweep gas (bandwidth)',
                'group_name'  => 'sweep',
            ],
            [
                'key'         => 'native_sweep_gas_reserve_eth',
                'value'       => '0.002',
                'type'        => 'decimal',
                'description' => 'ETH to keep on HD address for sweep gas',
                'group_name'  => 'sweep',
            ],

            // Native coin fee percentage (platform fee on native payments)
            [
                'key'         => 'fee_bnb_gateway',
                'value'       => '1.0',
                'type'        => 'decimal',
                'description' => 'Default platform fee % for BNB gateway',
                'group_name'  => 'fees',
            ],
            [
                'key'         => 'fee_trx_gateway',
                'value'       => '1.0',
                'type'        => 'decimal',
                'description' => 'Default platform fee % for TRX gateway',
                'group_name'  => 'fees',
            ],
            [
                'key'         => 'fee_eth_gateway',
                'value'       => '1.0',
                'type'        => 'decimal',
                'description' => 'Default platform fee % for ETH gateway',
                'group_name'  => 'fees',
            ],

            // Native coin withdrawal settings
            [
                'key'         => 'min_withdrawal_bnb',
                'value'       => '0.01',
                'type'        => 'decimal',
                'description' => 'Minimum BNB withdrawal amount',
                'group_name'  => 'payout',
            ],
            [
                'key'         => 'min_withdrawal_trx',
                'value'       => '10',
                'type'        => 'decimal',
                'description' => 'Minimum TRX withdrawal amount',
                'group_name'  => 'payout',
            ],
            [
                'key'         => 'min_withdrawal_eth',
                'value'       => '0.005',
                'type'        => 'decimal',
                'description' => 'Minimum ETH withdrawal amount',
                'group_name'  => 'payout',
            ],

            // Enable/disable native coins
            [
                'key'         => 'bnb_gateway_enabled',
                'value'       => 'true',
                'type'        => 'boolean',
                'description' => 'Enable BNB payment acceptance',
                'group_name'  => 'features',
            ],
            [
                'key'         => 'trx_gateway_enabled',
                'value'       => 'true',
                'type'        => 'boolean',
                'description' => 'Enable TRX payment acceptance',
                'group_name'  => 'features',
            ],
            [
                'key'         => 'eth_gateway_enabled',
                'value'       => 'true',
                'type'        => 'boolean',
                'description' => 'Enable ETH payment acceptance',
                'group_name'  => 'features',
            ],
        ];

        foreach ($settings as $setting) {
            DB::table('system_settings')->insertOrIgnore($setting);
        }
    }

    public function down(): void
    {
        $keys = [
            'required_confirmations_bnb',
            'required_confirmations_trx',
            'required_confirmations_eth',
            'sweep_threshold_bnb',
            'sweep_threshold_trx',
            'sweep_threshold_eth',
            'native_sweep_gas_reserve_bnb',
            'native_sweep_gas_reserve_trx',
            'native_sweep_gas_reserve_eth',
            'fee_bnb_gateway',
            'fee_trx_gateway',
            'fee_eth_gateway',
            'min_withdrawal_bnb',
            'min_withdrawal_trx',
            'min_withdrawal_eth',
            'bnb_gateway_enabled',
            'trx_gateway_enabled',
            'eth_gateway_enabled',
        ];

        DB::table('system_settings')->whereIn('key', $keys)->delete();
    }
};