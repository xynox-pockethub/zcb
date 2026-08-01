<?php
// database/migrations/2024_01_01_000014_add_payout_complete_ledger_type.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL: modify ENUM to add new value
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE settlement_wallet_ledger
                MODIFY COLUMN entry_type ENUM(
                    'credit_payment',
                    'credit_conversion_in',
                    'credit_payout_reversal',
                    'credit_admin_adjustment',
                    'debit_platform_fee',
                    'debit_gas_fee',
                    'debit_conversion_out',
                    'debit_conversion_fee',
                    'debit_payout_lock',
                    'debit_payout_complete',
                    'debit_admin_adjustment'
                ) NOT NULL
            ");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE settlement_wallet_ledger
                MODIFY COLUMN entry_type ENUM(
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
                ) NOT NULL
            ");
        }
    }
};