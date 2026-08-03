<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantAssetBalance extends Model
{
    protected $fillable = [
        'merchant_id', 'asset_key', 'asset', 'chain', 'decimals',
        'available', 'pending', 'locked', 'total_received', 'total_withdrawn', 'total_converted',
    ];

    protected $casts = [
        'decimals' => 'integer',
        'available' => 'decimal:18', 'pending' => 'decimal:18', 'locked' => 'decimal:18',
        'total_received' => 'decimal:18', 'total_withdrawn' => 'decimal:18', 'total_converted' => 'decimal:18',
    ];

    public function merchant() { return $this->belongsTo(Merchant::class); }
    public function ledgerEntries() { return $this->hasMany(MerchantAssetLedgerEntry::class); }
}
