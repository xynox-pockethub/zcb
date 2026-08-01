<?php
// database/migrations/2026_07_30_000001_add_unique_index_tatum_webhook_tx_hash.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX: Add unique index on tx_hash for race condition protection
        //      Prevents two identical webhooks from creating duplicate events
        //      Note: tx_hash can be NULL (some events don't have it)
        //      MySQL unique index allows multiple NULLs
        Schema::table('tatum_webhook_events', function (Blueprint $table) {
            // Drop existing non-unique index first
            $table->dropIndex('tatum_webhook_events_tx_hash_index');
            // Add unique index (NULLs are excluded from uniqueness in MySQL)
            $table->unique('tx_hash', 'tatum_webhook_events_tx_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tatum_webhook_events', function (Blueprint $table) {
            $table->dropUnique('tatum_webhook_events_tx_hash_unique');
            $table->index('tx_hash', 'tatum_webhook_events_tx_hash_index');
        });
    }
};