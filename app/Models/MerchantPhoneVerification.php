<?php
// app/Models/MerchantPhoneVerification.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantPhoneVerification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'merchant_id',
        'phone',
        'otp',
        'attempts',
        'max_attempts',
        'expires_at',
        'verified_at',
    ];

    protected $casts = [
        'expires_at'  => 'datetime',
        'verified_at' => 'datetime',
        'created_at'  => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isLocked(): bool
    {
        return $this->attempts >= $this->max_attempts;
    }

    public function isVerified(): bool
    {
        return !is_null($this->verified_at);
    }

    public function incrementAttempts(): void
    {
        $this->increment('attempts');
    }
}