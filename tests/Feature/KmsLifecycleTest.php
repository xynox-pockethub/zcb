<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\BlockchainTransaction;
use Illuminate\Support\Str;

class KmsLifecycleTest extends TestCase
{
    public function test_kms_approval_endpoint_matches_kms_tx_ref_and_handles_finalized()
    {
        // Skip on non-MySQL DB because migrations include MySQL-specific statements
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Requires MySQL DB connection for full migration compatibility');
        }

        // Ensure fresh migrations
        $this->artisan('migrate:fresh');

        // Create a blockchain transaction with a KMS pending reference
        $kmsRef = (string) Str::uuid();

        $btx = BlockchainTransaction::create([
            'uuid' => (string) Str::uuid(),
            'payment_order_id' => null,
            'merchant_id' => null,
            'tx_type' => 'sweep_hd_to_main',
            'chain' => 'BEP20',
            'token' => 'USDT',
            'from_address' => '0xfrom',
            'to_address' => '0xto',
            'amount' => 1.0,
            'kms_tx_ref' => $kmsRef,
            'tx_hash' => null,
            'status' => 'broadcasting',
        ]);

        // First: KMS daemon calls the approval endpoint with the pending ref
        $response = $this->get('/kms-approve/' . $kmsRef);
        $response->assertStatus(200);

        // Simulate KMS resolution: update the record to final tx hash
        $txId = '0x' . str_repeat('a', 64);
        $btx->update(['tx_hash' => $txId, 'status' => 'confirmed']);

        // KMS may call approve again; endpoint should return 200 for finalized tx
        $response2 = $this->get('/kms-approve/' . $kmsRef);
        $response2->assertStatus(200);
    }
}
