<?php
// database/migrations/2024_01_01_000002_create_merchant_verifications_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Email Verifications
        Schema::create('merchant_email_verifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('token', 128);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('token');
            $table->index('merchant_id');
        });

        // Login History
        Schema::create('merchant_login_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('ip_address', 45);
            $table->text('user_agent')->nullable();
            $table->string('country', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->enum('status', ['success', 'failed', 'blocked']);
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('merchant_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_login_history');
        Schema::dropIfExists('merchant_email_verifications');
    }
};