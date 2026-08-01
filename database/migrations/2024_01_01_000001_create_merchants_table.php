<?php
// database/migrations/2024_01_01_000001_create_merchants_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('account_type', ['inr', 'usdt']);
            $table->string('business_name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();

            // Phone kept for display/contact purposes only
            // No OTP verification via phone
            $table->string('phone', 20)->nullable();

            $table->string('password');
            $table->string('country', 100)->default('India');
            $table->string('timezone', 50)->default('Asia/Kolkata');
            $table->enum('status', ['active', 'suspended', 'banned'])
                  ->default('active');
            $table->text('suspension_reason')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->unsignedBigInteger('suspended_by')->nullable();
            $table->decimal('fee_inr_in_inr_out', 5, 4)->default(2.0000);
            $table->decimal('fee_usdt_in_usdt_out', 5, 4)->default(1.0000);
            $table->string('webhook_url', 500)->nullable();
            $table->string('webhook_secret', 128)->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('account_type');
            $table->index('status');
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchants');
    }
};