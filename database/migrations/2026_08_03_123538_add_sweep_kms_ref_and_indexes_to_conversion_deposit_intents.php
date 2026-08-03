<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Adds sweep_kms_ref and indexes to conversion_deposit_intents.
     */
    public function up(): void
    {
        Schema::table('conversion_deposit_intents', function (Blueprint $table) {
            if (!Schema::hasColumn('conversion_deposit_intents', 'sweep_kms_ref')) {
                $table->string('sweep_kms_ref')->nullable()->after('sweep_tx_hash')->index();
            }

            // Add index on status to speed up queries for queue dispatchers
            if (!Schema::hasColumn('conversion_deposit_intents', 'status')) {
                // If status column doesn't exist for some reason, skip index
            } else {
                $table->index('status', 'conversion_deposit_intents_status_index');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('conversion_deposit_intents', function (Blueprint $table) {
            if (Schema::hasColumn('conversion_deposit_intents', 'sweep_kms_ref')) {
                $table->dropIndex(['sweep_kms_ref']);
                $table->dropColumn('sweep_kms_ref');
            }

            if (Schema::hasColumn('conversion_deposit_intents', 'status')) {
                $sm = Schema::getConnection()->getDoctrineSchemaManager();
                // Attempt to drop the index if it exists
                try {
                    $table->dropIndex('conversion_deposit_intents_status_index');
                } catch (\Exception $e) {
                    // ignore if index does not exist
                }
            }
        });
    }
};
