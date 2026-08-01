<?php
// database/migrations/2024_01_01_000003_create_merchant_security_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 2FA
        Schema::create('merchant_two_factor_auth', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->string('secret', 255);
            $table->boolean('is_enabled')->default(false);
            $table->timestamp('enabled_at')->nullable();
            $table->text('recovery_codes')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');
        });

        // KYC — INR merchants only
        Schema::create('merchant_kyc', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->string('full_name', 255);
            $table->date('date_of_birth')->nullable();
            $table->string('nationality', 100)->nullable();
            $table->enum('business_type', [
                'individual', 'company', 'llp', 'partnership'
            ])->nullable();
            $table->string('business_registration_no', 100)->nullable();
            $table->string('gst_number', 50)->nullable();
            $table->string('pan_number', 20)->nullable();
            $table->string('website_url', 500)->nullable();
            $table->enum('status', [
                'not_submitted', 'submitted', 'under_review',
                'approved', 'rejected', 'more_info_needed'
            ])->default('not_submitted');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('review_notes')->nullable();
            $table->tinyInteger('resubmission_count')->default(0);
            $table->timestamp('last_resubmitted_at')->nullable();
            $table->timestamps();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->index('status');
        });

        // KYC Documents — INR merchants only
        Schema::create('merchant_kyc_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('kyc_id');
            $table->enum('document_type', [
                'pan_card', 'aadhaar_front', 'aadhaar_back',
                'passport', 'business_registration', 'gst_certificate',
                'address_proof', 'bank_statement', 'selfie_with_id', 'other'
            ]);
            $table->string('original_name', 255);
            $table->string('file_path', 500);
            $table->string('file_hash', 64);
            $table->integer('file_size');
            $table->string('mime_type', 100);
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('merchant_id')
                  ->references('id')->on('merchants')
                  ->onDelete('cascade');

            $table->foreign('kyc_id')
                  ->references('id')->on('merchant_kyc')
                  ->onDelete('cascade');

            $table->index('merchant_id');
            $table->index('kyc_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_kyc_documents');
        Schema::dropIfExists('merchant_kyc');
        Schema::dropIfExists('merchant_two_factor_auth');
    }
};