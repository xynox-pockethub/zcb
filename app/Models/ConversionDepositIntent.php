<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversionDepositIntent extends Model
{
    protected $fillable = [
        'uuid','merchant_id','asset_key','asset','chain','decimals','expected_amount','received_amount',
        'deposit_address','hd_address_id','payment_tx_hash','sweep_tx_hash','sweep_kms_ref','conversion_id','status',
        'expires_at','confirmed_at','swept_at','failure_reason',
    ];
    protected $casts = [
        'decimals' => 'integer', 'expected_amount' => 'decimal:18', 'received_amount' => 'decimal:18',
        'expires_at' => 'datetime', 'confirmed_at' => 'datetime', 'swept_at' => 'datetime',
    ];
    public function merchant() { return $this->belongsTo(Merchant::class); }
    public function conversion() { return $this->belongsTo(Conversion::class); }
    public function isExpired(): bool { return $this->expires_at !== null && $this->expires_at->isPast(); }
}
