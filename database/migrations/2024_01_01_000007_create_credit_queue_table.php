<?php
// database/migrations/2024_01_01_000007_create_credit_queue_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Credit Batches
        Schema::create('credit_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->enum('currency', ['USDT', 'INR']);
            $table->timestamp('batch_window');
            $table->string('timing_type', 20);
            $table->integer('payment_count')->default(0);
            $table->decimal('total_amount', 18, 6)->default(0);
            $table->enum('status', [
                'pending', 'processing', 'completed', 'failed'
            ])->default('pending');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->unique(['merchant_id', 'currency', 'batch_window']);
            $table->index(['batch_window', 'status']);
            $table->index('merchant_id');
            $table->index('status');
        });

        // Credit Queue
        Schema::create('credit_queue', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('payment_order_id');
            $table->enum('currency', ['USDT', 'INR']);
            $table->decimal('amount', 18, 6);
            $table->timestamp('payment_confirmed_at');
            $table->timestamp('credit_after');
            $table->timestamp('batch_window')->nullable();
            $table->string('timing_type', 20);
            $table->json('timing_config');
            $table->enum('status', [
                'waiting', 'credited', 'cancelled', 'on_hold'
            ])->default('waiting');
            $table->timestamp('credited_at')->nullable();
            $table->unsignedBigInteger('credit_batch_id')->nullable();
            $table->text('hold_reason')->nullable();
            $table->unsignedBigInteger('held_by')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants');

            $table->index(['batch_window', 'status']);
            $table->index(['credit_after', 'status']);
            $table->index(['merchant_id', 'status']);
            $table->index('currency');
            $table->index('credit_batch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_queue');
        Schema::dropIfExists('credit_batches');
    }
};