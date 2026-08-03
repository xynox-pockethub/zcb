<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Adds a nullable JSON column `release_context` to credit_batches to persist admin release metadata.
     */
    public function up(): void
    {
        Schema::table('credit_batches', function (Blueprint $table) {
            if (!Schema::hasColumn('credit_batches', 'release_context')) {
                $table->json('release_context')->nullable()->after('processed_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('credit_batches', function (Blueprint $table) {
            if (Schema::hasColumn('credit_batches', 'release_context')) {
                $table->dropColumn('release_context');
            }
        });
    }
};
