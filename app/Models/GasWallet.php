<?php
// app/Models/GasWallet.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;

class GasWallet extends Model
{
    protected $fillable = [
        'chain', 'native_token', 'address',
        'tatum_signature_id', 'signature_type',
        'cached_native_balance', 'balance_updated_at',
        'low_balance_alert_threshold', 'is_active',
    ];

    protected $hidden = ['tatum_signature_id'];

    protected $casts = [
        'cached_native_balance'       => 'decimal:8',
        'balance_updated_at'          => 'datetime',
        'low_balance_alert_threshold' => 'decimal:8',
        'is_active'                   => 'boolean',
    ];

    // FIX: Use BCMath comparison for 8-decimal native token balance
    public function isBalanceLow(): bool
    {
        return MoneyService::compare(
            (string) $this->cached_native_balance,
            (string) $this->low_balance_alert_threshold,
            8
        ) < 0;
    }

    public static function getForChain(string $chain): self
    {
        return static::where('chain', $chain)
            ->where('is_active', true)
            ->firstOrFail();
    }
}