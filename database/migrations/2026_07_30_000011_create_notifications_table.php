<?php
// database/migrations/2026_07_30_000011_create_notifications_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();

            // Who receives this notification
            $table->enum('recipient_type', ['merchant', 'admin']);
            $table->unsignedBigInteger('recipient_id')
                  ->comment('merchant_id or admin_user_id');

            // Notification content
            $table->string('type', 50)
                  ->comment('payment_received, settlement_credited, etc');
            $table->string('title', 255);
            $table->text('message');
            $table->json('data')->nullable()
                  ->comment('Structured data: order_id, amount, etc');

            // Reference
            $table->string('reference_type', 50)->nullable()
                  ->comment('payment_order, payout, conversion, etc');
            $table->unsignedBigInteger('reference_id')->nullable();

            // Status
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();

            // Email tracking
            $table->boolean('email_sent')->default(false);
            $table->boolean('email_skipped')->default(false)
                  ->comment('True if merchant disabled this notification type');

            $table->timestamp('created_at')->useCurrent();

            // Indexes
            $table->index(['recipient_type', 'recipient_id', 'is_read'], 'notif_recipient_read');
            $table->index(['recipient_type', 'recipient_id', 'type'], 'notif_recipient_type');
            $table->index('created_at', 'notif_created_at');
        });

        // Add more notification preferences to existing table
        Schema::table('merchant_notification_preferences', function (Blueprint $table) {
            $table->boolean('email_welcome')->default(true)->after('email_low_balance');
            $table->boolean('email_kyc_submitted')->default(true)->after('email_welcome');
            // Mandatory notifications not listed here — always sent
        });

        // Add password reset columns to merchants table
        Schema::table('merchants', function (Blueprint $table) {
            $table->string('password_reset_token', 128)->nullable()->after('remember_token');
            $table->timestamp('password_reset_expires_at')->nullable()->after('password_reset_token');
        });

        // Add last_known_ips to merchants for IP change detection
        Schema::table('merchants', function (Blueprint $table) {
            $table->json('known_ips')->nullable()->after('last_login_ip')
                  ->comment('Array of IPs merchant has logged in from');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');

        Schema::table('merchant_notification_preferences', function (Blueprint $table) {
            $table->dropColumn(['email_welcome', 'email_kyc_submitted']);
        });

        Schema::table('merchants', function (Blueprint $table) {
            $table->dropColumn(['password_reset_token', 'password_reset_expires_at', 'known_ips']);
        });
    }
};