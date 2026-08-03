<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('payouts', function (Blueprint $table) {
            $table->string('inr_provider', 40)->nullable()->after('bank_account_id');
            $table->string('indpay_order_id', 255)->nullable()->unique()->after('inr_provider');
            $table->string('indpay_utr', 255)->nullable()->unique()->after('indpay_order_id');
            $table->string('indpay_txn_id', 255)->nullable()->after('indpay_utr');
            $table->json('indpay_raw_response')->nullable()->after('indpay_txn_id');
            $table->timestamp('provider_verified_at')->nullable()->after('indpay_raw_response');
        });
    }
    public function down(): void {
        Schema::table('payouts', function (Blueprint $table) {
            $table->dropUnique(['indpay_order_id']);
            $table->dropUnique(['indpay_utr']);
            $table->dropColumn(['inr_provider','indpay_order_id','indpay_utr','indpay_txn_id','indpay_raw_response','provider_verified_at']);
        });
    }
};
