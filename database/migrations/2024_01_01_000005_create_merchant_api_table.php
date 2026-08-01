<?php
// database/migrations/2024_01_01_000005_create_merchant_api_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // API Keys
        Schema::create('merchant_api_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('label', 100)->default('Default');
            $table->string('api_key', 64)->unique();
            $table->string('api_secret_hash', 255);
            $table->string('api_secret_preview', 20);
            $table->boolean('can_create_payment')->default(true);
            $table->boolean('can_read_payment')->default(true);
            $table->boolean('can_read_balance')->default(true);
            $table->json('allowed_ips')->nullable();
            $table->json('allowed_origins')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestamp('rotated_at')->nullable();
            $table->string('rotated_by', 50)->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('api_key');
            $table->index('merchant_id');
        });

        // Webhooks
        Schema::create('merchant_webhooks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('url', 500);
            $table->string('secret', 128);
            $table->boolean('on_payment_detecting')->default(true);
            $table->boolean('on_payment_confirmed')->default(true);
            $table->boolean('on_payment_expired')->default(true);
            $table->boolean('on_payment_partial')->default(true);
            $table->boolean('on_payment_late')->default(true);
            $table->boolean('on_settlement_credited')->default(true);
            $table->boolean('on_payout_completed')->default(true);
            $table->boolean('on_payout_failed')->default(true);
            $table->boolean('on_conversion_completed')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->tinyInteger('consecutive_failures')->default(0);
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('merchant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_webhooks');
        Schema::dropIfExists('merchant_api_keys');
    }
};