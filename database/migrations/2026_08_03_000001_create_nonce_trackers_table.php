<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nonce_trackers', function (Blueprint $table) {
            $table->id();
            $table->string('wallet_address', 100);
            $table->string('chain', 20);
            $table->unsignedInteger('current_nonce')->default(0);
            $table->unsignedInteger('last_confirmed_nonce')->default(0);
            $table->json('pending_nonces')->nullable();
            $table->timestamps();

            $table->unique(['wallet_address', 'chain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nonce_trackers');
    }
};
