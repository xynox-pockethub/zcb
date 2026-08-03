<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('conversion_deposit_intents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->string('asset_key', 40); // Input asset and exact chain
            $table->string('asset', 12);
            $table->string('chain', 12)->nullable();
            $table->unsignedTinyInteger('decimals');
            $table->decimal('expected_amount', 36, 18)->nullable();
            $table->decimal('received_amount', 36, 18)->nullable();
            $table->string('deposit_address', 120)->nullable()->unique();
            $table->unsignedBigInteger('hd_address_id')->nullable();
            $table->string('payment_tx_hash', 150)->nullable()->unique();
            $table->string('sweep_tx_hash', 150)->nullable()->unique();
            $table->unsignedBigInteger('conversion_id')->nullable();
            $table->enum('status', ['created','awaiting_payment','detected','confirming','sweeping_to_treasury','ready_to_convert','converted','expired','failed','manual_review'])->default('created');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('swept_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
            $table->foreign('merchant_id')->references('id')->on('merchants')->onDelete('cascade');
            $table->index(['merchant_id','status']);
            $table->index(['asset_key','status']);
            $table->index('conversion_id');
        });
    }
    public function down(): void { Schema::dropIfExists('conversion_deposit_intents'); }
};
