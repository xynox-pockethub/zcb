<?php
// database/migrations/2024_01_01_000013_fix_api_secret_column.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fix: rename api_secret_hash to api_secret_encrypted
        // Column stores Laravel encrypt() output, not bcrypt hash
        Schema::table('merchant_api_keys', function (Blueprint $table) {
            $table->renameColumn('api_secret_hash', 'api_secret_encrypted');
        });

        // Fix: hd_deposit_addresses needs to be created AFTER payment_orders
        // The FK reference is already correct but let's add explicit constraint
        // if it wasn't created properly
        // (This only applies if migration 000008 ran before 000009)
    }

    public function down(): void
    {
        Schema::table('merchant_api_keys', function (Blueprint $table) {
            $table->renameColumn('api_secret_encrypted', 'api_secret_hash');
        });
    }
};