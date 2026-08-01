<?php
// database/migrations/2026_07_30_000002_add_missing_foreign_keys.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // credit_queue.payment_order_id FK
        Schema::table('credit_queue', function (Blueprint $table) {
            $table->foreign('payment_order_id')
                  ->references('id')
                  ->on('payment_orders')
                  ->onDelete('cascade');
        });

        // hd_deposit_addresses.payment_order_id FK
        // Note: already has payment_order_id column, just missing FK
        Schema::table('hd_deposit_addresses', function (Blueprint $table) {
            $table->foreign('payment_order_id')
                  ->references('id')
                  ->on('payment_orders')
                  ->onDelete('cascade');
        });

        // Add index on payouts.to_wallet_address for address-based lookups
        Schema::table('payouts', function (Blueprint $table) {
            $table->index('to_wallet_address', 'payouts_to_wallet_address_index');
        });
    }

    public function down(): void
    {
        Schema::table('credit_queue', function (Blueprint $table) {
            $table->dropForeign(['payment_order_id']);
        });

        Schema::table('hd_deposit_addresses', function (Blueprint $table) {
            $table->dropForeign(['payment_order_id']);
        });

        Schema::table('payouts', function (Blueprint $table) {
            $table->dropIndex('payouts_to_wallet_address_index');
        });
    }
};