<?php
// database/migrations/2024_01_01_000006_create_settlement_timing_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Platform defaults
        Schema::create('settlement_timing_defaults', function (Blueprint $table) {
            $table->id();
            $table->enum('currency', ['USDT', 'INR']);
            $table->enum('timing_type', [
                'instant', 'hourly', 'daily', 'weekly', 'manual'
            ])->default('hourly');
            $table->time('daily_cutoff_time')->default('06:00:00');
            $table->string('daily_timezone', 50)->default('Asia/Kolkata');
            $table->tinyInteger('weekly_day')->default(1);
            $table->time('weekly_time')->default('06:00:00');
            $table->decimal('min_credit_amount_usdt', 18, 6)->default(0);
            $table->decimal('min_credit_amount_inr', 18, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique('currency');
        });

        DB::table('settlement_timing_defaults')->insert([
            ['currency' => 'USDT', 'timing_type' => 'hourly'],
            ['currency' => 'INR',  'timing_type' => 'hourly'],
        ]);

        // Per merchant overrides
        Schema::create('merchant_settlement_timing', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('currency', ['USDT', 'INR']);
            $table->boolean('use_custom_timing')->default(false);
            $table->enum('timing_type', [
                'instant', 'hourly', 'daily', 'weekly', 'manual'
            ])->default('hourly');
            $table->time('daily_cutoff_time')->default('06:00:00');
            $table->string('daily_timezone', 50)->default('Asia/Kolkata');
            $table->tinyInteger('weekly_day')->default(1);
            $table->time('weekly_time')->default('06:00:00');
            $table->decimal('min_credit_amount', 18, 6)->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->text('update_reason')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->unique(['merchant_id', 'currency']);
        });

        // Audit trail
        Schema::create('settlement_timing_audit', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('currency', ['USDT', 'INR']);
            $table->unsignedBigInteger('changed_by');
            $table->text('change_reason')->nullable();
            $table->boolean('old_use_custom')->nullable();
            $table->string('old_timing_type', 20)->nullable();
            $table->time('old_daily_cutoff')->nullable();
            $table->tinyInteger('old_weekly_day')->nullable();
            $table->time('old_weekly_time')->nullable();
            $table->boolean('new_use_custom');
            $table->string('new_timing_type', 20);
            $table->time('new_daily_cutoff')->nullable();
            $table->tinyInteger('new_weekly_day')->nullable();
            $table->time('new_weekly_time')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index('merchant_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_timing_audit');
        Schema::dropIfExists('merchant_settlement_timing');
        Schema::dropIfExists('settlement_timing_defaults');
    }
};