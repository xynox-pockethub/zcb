<?php
// app/Http/Controllers/Merchant/KycController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantKyc;
use App\Models\MerchantKycDocument;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class KycController extends Controller
{
    public function __construct(
        private NotificationService $notificationService
    ) {}

    // ─── Get KYC Status ───────────────────────────────────────

    public function status(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $kyc = MerchantKyc::where('merchant_id', $merchant->id)
            ->with('documents')
            ->first();

        if (!$kyc) {
            return response()->json([
                'success' => true,
                'data'    => [
                    'status'         => 'not_submitted',
                    'can_submit'     => $merchant->isInr(),
                    'kyc'            => null,
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'status'            => $kyc->status,
                'can_resubmit'      => in_array($kyc->status, ['rejected', 'more_info_needed']),
                'rejection_reason'  => $kyc->rejection_reason,
                'review_notes'      => $kyc->review_notes,
                'submitted_at'      => $kyc->submitted_at,
                'reviewed_at'       => $kyc->reviewed_at,
                'resubmission_count'=> $kyc->resubmission_count,
                'documents'         => $kyc->documents->map(fn($d) => [
                    'id'            => $d->id,
                    'document_type' => $d->document_type,
                    'status'        => $d->status,
                    'rejection_reason' => $d->rejection_reason,
                    'uploaded_at'   => $d->created_at,
                ]),
            ],
        ]);
    }

    // ─── Submit KYC ───────────────────────────────────────────

    public function submit(Request $request): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        // Only INR merchants need KYC
        if (!$merchant->isInr()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'NOT_REQUIRED',
                    'message' => 'KYC is only required for INR account merchants',
                ],
            ], 422);
        }

        $request->validate([
            'full_name'                => ['required', 'string', 'max:255'],
            'date_of_birth'            => ['sometimes', 'date', 'before:-18 years'],
            'nationality'              => ['sometimes', 'string', 'max:100'],
            'business_type'            => ['required', 'in:individual,company,llp,partnership'],
            'business_registration_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'gst_number'               => ['sometimes', 'nullable', 'string', 'max:50'],
            'pan_number'               => ['sometimes', 'nullable', 'string', 'max:20'],
            'website_url'              => ['sometimes', 'nullable', 'url', 'max:500'],
            // Documents
            'documents'                => ['required', 'array', 'min:1'],
            'documents.*.type'         => ['required', 'in:pan_card,aadhaar_front,aadhaar_back,passport,business_registration,gst_certificate,address_proof,bank_statement,selfie_with_id,other'],
            'documents.*.file'         => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,pdf'],
        ]);

        // Check existing KYC status
        $existingKyc = MerchantKyc::where('merchant_id', $merchant->id)->first();

        if ($existingKyc) {
            // Cannot resubmit if under review or approved
            if (in_array($existingKyc->status, ['submitted', 'under_review', 'approved'])) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'ALREADY_SUBMITTED',
                        'message' => "KYC is already {$existingKyc->status}. Cannot resubmit.",
                    ],
                ], 422);
            }
        }

        DB::transaction(function () use ($merchant, $request, $existingKyc) {

            // Create or update KYC record
            $kyc = MerchantKyc::updateOrCreate(
                ['merchant_id' => $merchant->id],
                [
                    'full_name'                => $request->full_name,
                    'date_of_birth'            => $request->date_of_birth,
                    'nationality'              => $request->nationality,
                    'business_type'            => $request->business_type,
                    'business_registration_no' => $request->business_registration_no,
                    'gst_number'               => $request->gst_number,
                    'pan_number'               => $request->pan_number,
                    'website_url'              => $request->website_url,
                    'status'                   => 'submitted',
                    'submitted_at'             => now(),
                    'rejection_reason'         => null,
                    'review_notes'             => null,
                    'resubmission_count'       => $existingKyc
                        ? $existingKyc->resubmission_count + 1
                        : 0,
                    'last_resubmitted_at'      => $existingKyc ? now() : null,
                ]
            );

            // Store documents
            foreach ($request->documents as $doc) {
                $file      = $doc['file'];
                $hash      = hash_file('sha256', $file->getRealPath());
                $path      = $file->store("kyc/{$merchant->id}", 'local');

                MerchantKycDocument::create([
                    'merchant_id'   => $merchant->id,
                    'kyc_id'        => $kyc->id,
                    'document_type' => $doc['type'],
                    'original_name' => $file->getClientOriginalName(),
                    'file_path'     => $path,
                    'file_hash'     => $hash,
                    'file_size'     => $file->getSize(),
                    'mime_type'     => $file->getMimeType(),
                    'status'        => 'pending',
                ]);
            }
        });

        // Send KYC submitted notification (triggers email if enabled)
        $this->notificationService->sendKycSubmittedConfirmation($merchant);

        // Alert admin
        $this->notificationService->alertAdmin(
            'New KYC Submission',
            "Merchant #{$merchant->id} ({$merchant->business_name}) submitted KYC documents.\n" .
            "Please review at: /admin/kyc"
        );

        return response()->json([
            'success' => true,
            'message' => 'KYC documents submitted successfully. Review typically takes 48 hours.',
        ], 201);
    }
}