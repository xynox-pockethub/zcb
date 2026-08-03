<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationSweepFieldsTest extends TestCase
{
    public function test_sweep_kms_ref_column_exists_on_conversion_deposit_intents()
    {
        $this->assertTrue(
            Schema::hasColumn('conversion_deposit_intents', 'sweep_kms_ref'),
            'Expected conversion_deposit_intents.sweep_kms_ref column to exist'
        );

        $this->assertTrue(
            Schema::hasColumn('conversion_deposit_intents', 'status'),
            'Expected conversion_deposit_intents.status column to exist'
        );
    }
}
