<?php
// database/migrations/2026_07_30_000010_add_invoice_fields_to_payment_orders.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_orders', function (Blueprint $table) {
            // Invoice number: INV-2024-00001 (auto-generated on confirmation)
            $table->string('invoice_number', 30)
                  ->nullable()
                  ->unique()
                  ->after('uuid')
                  ->comment('Generated on payment confirmation');

            // Invoice metadata
            $table->timestamp('invoice_generated_at')
                  ->nullable()
                  ->after('invoice_number');

            // Index for invoice lookups
            $table->index('invoice_number', 'payment_orders_invoice_number_index');
        });

        // Invoice counter in system_settings
        DB::table('system_settings')->insertOrIgnore([
            'key'         => 'invoice_counter',
            'value'       => '0',
            'type'        => 'integer',
            'description' => 'Auto-incrementing invoice counter',
            'group_name'  => 'system',
        ]);
    }

    public function down(): void
    {
        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropIndex('payment_orders_invoice_number_index');
            $table->dropColumn(['invoice_number', 'invoice_generated_at']);
        });

        DB::table('system_settings')
            ->where('key', 'invoice_counter')
            ->delete();
    }
};