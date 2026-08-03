<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_orders', function (Blueprint $table) {
            $table->string('inr_provider', 40)->nullable()->after('inr_payment_method');
            $table->string('inr_payment_purpose', 40)->default('gateway')->after('inr_provider');
            $table->string('indpay_order_id', 255)->nullable()->unique()->after('payu_order_id');
            $table->text('indpay_upi_uri')->nullable()->after('indpay_order_id');
            $table->json('indpay_raw_response')->nullable()->after('indpay_upi_uri');
            $table->string('indpay_utr', 255)->nullable()->unique()->after('indpay_raw_response');
            $table->timestamp('provider_verified_at')->nullable()->after('indpay_utr');
            $table->index(['inr_provider', 'inr_payment_purpose']);
        });

        Schema::create('indpay_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider_order_id', 255)->nullable()->index();
            $table->string('provider_txn_id', 255)->nullable()->index();
            $table->string('status', 40)->nullable();
            $table->json('payload');
            $table->string('source_ip', 45)->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->text('processing_error')->nullable();
            $table->timestamps();
            $table->index(['provider_order_id', 'processed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indpay_webhook_events');
        Schema::table('payment_orders', function (Blueprint $table) {
            $table->dropIndex(['inr_provider', 'inr_payment_purpose']);
            $table->dropUnique(['indpay_order_id']);
            $table->dropUnique(['indpay_utr']);
            $table->dropColumn([
                'inr_provider', 'inr_payment_purpose', 'indpay_order_id',
                'indpay_upi_uri', 'indpay_raw_response', 'indpay_utr',
                'provider_verified_at',
            ]);
        });
    }
};
