<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use App\Models\BlockchainTransaction;

class BlockchainTransactionFillableTest extends TestCase
{
    public function test_kms_tx_ref_is_fillable()
    {
        $model = new BlockchainTransaction();

        $this->assertContains('kms_tx_ref', $model->getFillable(), 'kms_tx_ref must be in $fillable to allow mass-assignment persistence');
    }
}
