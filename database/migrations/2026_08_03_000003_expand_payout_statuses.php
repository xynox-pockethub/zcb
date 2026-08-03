<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payouts')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE payouts MODIFY COLUMN status ENUM('pending','approved','processing','in_transit','completed','failed','reversed','rejected','manual_review') NOT NULL DEFAULT 'pending'");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE payouts MODIFY COLUMN status ENUM('pending','approved','processing','in_transit','completed','failed','reversed','rejected') NOT NULL DEFAULT 'pending'");
        }
    }
};
