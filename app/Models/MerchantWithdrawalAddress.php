<?php
// app/Models/MerchantWithdrawalAddress.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class MerchantWithdrawalAddress extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'merchant_id',
        'chain',
        'address',
        'label',
        'is_verified',
        'verified_at',
        'verified_by',
        'available_after',
        'is_primary',
        'is_active',
    ];

    protected $casts = [
        'is_verified'    => 'boolean',
        'is_primary'     => 'boolean',
        'is_active'      => 'boolean',
        'verified_at'    => 'datetime',
        'available_after'=> 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function isAvailable(): bool
    {
        return $this->is_verified
            && $this->is_active
            && !is_null($this->available_after)
            && $this->available_after->isPast();
    }

    public function coolingHoursRemaining(): float
    {
        if (!$this->available_after || $this->available_after->isPast()) {
            return 0;
        }
        return round(now()->diffInMinutes($this->available_after) / 60, 2);
    }
}