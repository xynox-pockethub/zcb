<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Authoritative asset/chain balances. Existing wide settlement-wallet columns
 * remain as legacy display/cache columns during migration and must not be used
 * for new chain-sensitive custody decisions.
 */
return new class extends Migration {
    public function up(): void {
        Schema::create('merchant_asset_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('asset_key', 40); // USDT:ERC20, USDT:BEP20, USDT:TRC20, ETH:ERC20, BNB:BEP20, TRX:TRC20, INR
            $table->string('asset', 12);
            $table->string('chain', 12)->nullable();
            $table->unsignedTinyInteger('decimals');
            $table->decimal('available', 36, 18)->default(0);
            $table->decimal('pending', 36, 18)->default(0);
            $table->decimal('locked', 36, 18)->default(0);
            $table->decimal('total_received', 36, 18)->default(0);
            $table->decimal('total_withdrawn', 36, 18)->default(0);
            $table->decimal('total_converted', 36, 18)->default(0);
            $table->timestamps();
            $table->foreign('merchant_id')->references('id')->on('merchants')->onDelete('cascade');
            $table->unique(['merchant_id', 'asset_key']);
            $table->index(['asset_key', 'available']);
        });

        Schema::create('merchant_asset_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('merchant_asset_balance_id');
            $table->string('asset_key', 40);
            $table->string('entry_type', 60);
            $table->enum('direction', ['credit', 'debit']);
            $table->decimal('amount', 36, 18);
            $table->decimal('available_before', 36, 18);
            $table->decimal('available_after', 36, 18);
            $table->string('reference_type', 80);
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->uuid('reference_uuid')->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->text('description')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign('merchant_id')->references('id')->on('merchants')->onDelete('cascade');
            $table->foreign('merchant_asset_balance_id', 'mal_balance_fk')->references('id')->on('merchant_asset_balances')->onDelete('cascade');
            // Explicit short names: MySQL identifiers are limited to 64 characters.
            $table->index(['merchant_id', 'asset_key', 'created_at'], 'idx_mal_merchant_asset_created');
            $table->index(['reference_type', 'reference_id'], 'idx_mal_reference');
        });
    }
    public function down(): void {
        Schema::dropIfExists('merchant_asset_ledger_entries');
        Schema::dropIfExists('merchant_asset_balances');
    }
};
