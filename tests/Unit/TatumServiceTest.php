<?php

namespace Tests\Unit;

use Tests\TestCase;
use Illuminate\Support\Facades\Http;
use App\Services\TatumService;

class TatumServiceTest extends TestCase
{
    public function test_get_evmt_transaction_normalizes_single_object_to_list()
    {
        $base = config('services.tatum.base_url', 'https://api.tatum.io');
        $endpoint = $base . '/v4/data/transactions/hash';

        $singleEffect = [
            'transactionType' => 'fungible',
            'blockNumber' => 12345,
            'tokenAddress' => '0xdeadbeef',
            'amount' => '100.000000',
        ];

        Http::fake([
            $endpoint . '*' => Http::response($singleEffect, 200),
        ]);

        $svc = new TatumService();
        $effects = $svc->getEvmTransaction('BEP20', '0xabc');

        $this->assertIsArray($effects);
        $this->assertArrayHasKey(0, $effects);
        $this->assertEquals($singleEffect, $effects[0]);
    }

    public function test_get_kms_transaction_status_returns_typed_shape()
    {
        $kmsId = 'kms-123';
        $base = config('services.tatum.base_url', 'https://api.tatum.io');
        $endpoint = $base . '/v3/kms/' . $kmsId;

        $kmsResponse = [
            'id' => $kmsId,
            'txId' => '0xtx123',
            'completed' => true,
            'chain' => 'bsc',
        ];

        Http::fake([
            $endpoint . '*' => Http::response($kmsResponse, 200),
        ]);

        $svc = new TatumService();
        $status = $svc->getKmsTransactionStatus($kmsId);

        $this->assertIsArray($status);
        $this->assertArrayHasKey('id', $status);
        $this->assertArrayHasKey('tx_id', $status);
        $this->assertArrayHasKey('completed', $status);
        $this->assertEquals($kmsId, $status['id']);
        $this->assertEquals('0xtx123', $status['tx_id']);
        $this->assertTrue($status['completed']);
    }
}
