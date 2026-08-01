<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blockchain_transactions', function (Blueprint $table) {
            // Add a unique index on kms_tx_ref. Column is nullable so multiple NULLs allowed.
            // If the index already exists this will raise an error; migration should only run once.
            $table->unique('kms_tx_ref', 'blockchain_transactions_kms_tx_ref_unique');
        });
    }

    public function down(): void
    {
        Schema::table('blockchain_transactions', function (Blueprint $table) {
            $table->dropUnique('blockchain_transactions_kms_tx_ref_unique');
        });
    }
};
