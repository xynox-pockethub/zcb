<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {
            if (!Schema::hasColumn('merchant_exchange_config', 'usdt_to_inr_settlement_mode')) {
                $table->string('usdt_to_inr_settlement_mode', 32)
                    ->default('instant_pay')
                    ->after('usdt_to_inr_min_amount');
            }
        });

        Schema::table('conversions', function (Blueprint $table) {
            if (!Schema::hasColumn('conversions', 'payout_mode')) {
                $table->string('payout_mode', 32)->nullable()->after('status');
            }
            if (!Schema::hasColumn('conversions', 'payout_status')) {
                $table->string('payout_status', 32)->nullable()->after('payout_mode');
            }
            if (!Schema::hasColumn('conversions', 'payout_reference')) {
                $table->string('payout_reference', 255)->nullable()->after('payout_status');
            }
            if (!Schema::hasColumn('conversions', 'payout_notes')) {
                $table->text('payout_notes')->nullable()->after('payout_reference');
            }
            if (!Schema::hasColumn('conversions', 'payout_settled_at')) {
                $table->timestamp('payout_settled_at')->nullable()->after('payout_notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('merchant_exchange_config', function (Blueprint $table) {
            if (Schema::hasColumn('merchant_exchange_config', 'usdt_to_inr_settlement_mode')) {
                $table->dropColumn('usdt_to_inr_settlement_mode');
            }
        });

        Schema::table('conversions', function (Blueprint $table) {
            $drop = [];
            foreach (['payout_mode', 'payout_status', 'payout_reference', 'payout_notes', 'payout_settled_at'] as $column) {
                if (Schema::hasColumn('conversions', $column)) {
                    $drop[] = $column;
                }
            }
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });
    }
};

