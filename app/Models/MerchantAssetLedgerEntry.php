<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantAssetLedgerEntry extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'uuid', 'merchant_id', 'merchant_asset_balance_id', 'asset_key', 'entry_type',
        'direction', 'amount', 'available_before', 'available_after', 'reference_type',
        'reference_id', 'reference_uuid', 'idempotency_key', 'description', 'created_at',
    ];
    protected $casts = [
        'amount' => 'decimal:18', 'available_before' => 'decimal:18',
        'available_after' => 'decimal:18', 'created_at' => 'datetime',
    ];
}
