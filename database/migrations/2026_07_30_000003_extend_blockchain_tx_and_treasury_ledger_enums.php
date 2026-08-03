<?php
// database/migrations/2026_07_30_000003_extend_blockchain_tx_and_treasury_ledger_enums.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite has no ALTER ... MODIFY COLUMN / ENUM support. The base schema
        // remains sufficient for SQLite feature tests; MySQL is production DB.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // ── blockchain_transactions.tx_type ───────────────────
        // Add: treasury_external_withdrawal (Feature 1)
        // Add: native_coin_sweep            (Feature 3)
        DB::statement("
            ALTER TABLE blockchain_transactions
            MODIFY COLUMN tx_type
            ENUM(
                'customer_payment',
                'gas_to_hd_address',
                'sweep_hd_to_main',
                'sweep_fees_to_treasury',
                'payout_to_merchant',
                'conversion_payout_usdt',
                'gas_wallet_topup',
                'treasury_external_withdrawal',
                'native_coin_sweep'
            ) NOT NULL
        ");

        // ── treasury_ledger.entry_type ────────────────────────
        // Add: debit_external_withdrawal (Feature 1)
        DB::statement("
            ALTER TABLE treasury_ledger
            MODIFY COLUMN entry_type
            ENUM(
                'credit_fee_sweep',
                'credit_admin_topup',
                'debit_inr_to_usdt_payout',
                'debit_external_withdrawal'
            ) NOT NULL
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Revert blockchain_transactions.tx_type
        DB::statement("
            ALTER TABLE blockchain_transactions
            MODIFY COLUMN tx_type
            ENUM(
                'customer_payment',
                'gas_to_hd_address',
                'sweep_hd_to_main',
                'sweep_fees_to_treasury',
                'payout_to_merchant',
                'conversion_payout_usdt',
                'gas_wallet_topup'
            ) NOT NULL
        ");

        // Revert treasury_ledger.entry_type
        DB::statement("
            ALTER TABLE treasury_ledger
            MODIFY COLUMN entry_type
            ENUM(
                'credit_fee_sweep',
                'credit_admin_topup',
                'debit_inr_to_usdt_payout'
            ) NOT NULL
        ");
    }
};