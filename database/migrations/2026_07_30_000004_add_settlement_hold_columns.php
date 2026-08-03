<?php
// database/migrations/2026_07_30_000004_add_settlement_hold_columns.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // This migration includes MySQL ENUM alteration. Test database is SQLite.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // ── credit_batches: add hold tracking ─────────────────
        Schema::table('credit_batches', function (Blueprint $table) {
            $table->decimal('held_amount', 18, 6)
                  ->default('0.000000')
                  ->after('total_amount')
                  ->comment('Amount held by admin from this batch');

            $table->decimal('released_amount', 18, 6)
                  ->default('0.000000')
                  ->after('held_amount')
                  ->comment('Amount released from hold to next batch');

            $table->enum('hold_status', ['none', 'partial_hold', 'full_hold', 'released', 'moved_to_treasury'])
                  ->default('none')
                  ->after('released_amount');

            $table->text('hold_reason')
                  ->nullable()
                  ->after('hold_status');

            $table->unsignedBigInteger('held_by')
                  ->nullable()
                  ->after('hold_reason')
                  ->comment('admin_users.id');

            $table->timestamp('held_at')
                  ->nullable()
                  ->after('held_by');

            // Index for admin queries on hold_status
            $table->index(['hold_status', 'status'], 'credit_batches_hold_status_index');
        });

        // ── settlement_wallet_ledger: extend entry_type ENUM ──
        // Add: 'debit_settlement_hold', 'credit_hold_release'
        DB::statement("
            ALTER TABLE settlement_wallet_ledger
            MODIFY COLUMN entry_type
            ENUM(
                'credit_payment',
                'credit_conversion_in',
                'credit_payout_reversal',
                'credit_admin_adjustment',
                'credit_hold_release',
                'debit_platform_fee',
                'debit_gas_fee',
                'debit_conversion_out',
                'debit_conversion_fee',
                'debit_payout_lock',
                'debit_payout_complete',
                'debit_admin_adjustment',
                'debit_settlement_hold'
            ) NOT NULL
        ");

        // ── inr_pool_ledger: extend entry_type for hold ───────
        DB::statement("
            ALTER TABLE inr_pool_ledger
            MODIFY COLUMN entry_type
            ENUM(
                'credit_inr_payment',
                'credit_admin_topup',
                'credit_conversion_fee_inr',
                'credit_inr_to_usdt_conv',
                'credit_hold_release',
                'debit_inr_payout',
                'debit_usdt_to_inr_payout',
                'debit_settlement_hold'
            ) NOT NULL
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('credit_batches', function (Blueprint $table) {
            $table->dropIndex('credit_batches_hold_status_index');
            $table->dropColumn([
                'held_amount', 'released_amount',
                'hold_status', 'hold_reason',
                'held_by', 'held_at',
            ]);
        });

        DB::statement("
            ALTER TABLE settlement_wallet_ledger
            MODIFY COLUMN entry_type
            ENUM(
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

        DB::statement("
            ALTER TABLE inr_pool_ledger
            MODIFY COLUMN entry_type
            ENUM(
                'credit_inr_payment',
                'credit_admin_topup',
                'credit_conversion_fee_inr',
                'credit_inr_to_usdt_conv',
                'debit_inr_payout',
                'debit_usdt_to_inr_payout'
            ) NOT NULL
        ");
    }
};