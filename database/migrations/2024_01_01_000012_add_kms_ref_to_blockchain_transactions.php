<?php
// database/migrations/2024_01_01_000012_add_kms_ref_to_blockchain_transactions.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blockchain_transactions', function (Blueprint $table) {
            // KMS queue reference returned when using signatureId
            // May differ from tx_hash (which is the final on-chain hash)
            // When KMS is async: kms_tx_ref = signatureId ref
            //                    tx_hash = final blockchain txId after signing
            $table->string('kms_tx_ref', 100)
                  ->nullable()
                  ->after('tx_hash')
                  ->comment('KMS pending tx reference, before signing completes');

            $table->index('kms_tx_ref');
        });

        // Track whether each wallet signatureId is
        // mnemonic type (needs index) or private-key type (no index)
        Schema::table('hd_wallet_master_keys', function (Blueprint $table) {
            $table->enum('signature_type', ['mnemonic', 'private_key'])
                  ->default('mnemonic')
                  ->after('tatum_signature_id');
        });

        Schema::table('main_wallets', function (Blueprint $table) {
            $table->enum('signature_type', ['mnemonic', 'private_key'])
                  ->default('private_key')
                  ->after('tatum_signature_id');
        });

        Schema::table('treasury_wallets', function (Blueprint $table) {
            $table->enum('signature_type', ['mnemonic', 'private_key'])
                  ->default('private_key')
                  ->after('tatum_signature_id');
        });

        Schema::table('gas_wallets', function (Blueprint $table) {
            $table->enum('signature_type', ['mnemonic', 'private_key'])
                  ->default('private_key')
                  ->after('tatum_signature_id');
        });
    }

    public function down(): void
    {
        Schema::table('blockchain_transactions', function (Blueprint $table) {
            $table->dropIndex(['kms_tx_ref']);
            $table->dropColumn('kms_tx_ref');
        });

        Schema::table('hd_wallet_master_keys', function (Blueprint $table) {
            $table->dropColumn('signature_type');
        });

        Schema::table('main_wallets', function (Blueprint $table) {
            $table->dropColumn('signature_type');
        });

        Schema::table('treasury_wallets', function (Blueprint $table) {
            $table->dropColumn('signature_type');
        });

        Schema::table('gas_wallets', function (Blueprint $table) {
            $table->dropColumn('signature_type');
        });
    }
};