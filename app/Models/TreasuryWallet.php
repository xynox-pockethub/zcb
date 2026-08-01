<?php
// app/Models/TreasuryWallet.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;

class TreasuryWallet extends Model
{
    protected $fillable = [
        'uuid', 'label', 'chain', 'native_token',
        'address', 'tatum_signature_id', 'signature_type',
        'cached_usdt_balance', 'cached_native_balance',
        'balance_updated_at', 'low_balance_alert_usdt', 'is_active',
    ];

    protected $hidden = ['tatum_signature_id'];

    protected $casts = [
        'cached_usdt_balance'   => 'decimal:6',
        'cached_native_balance' => 'decimal:8',
        'balance_updated_at'    => 'datetime',
        'is_active'             => 'boolean',
    ];

    public function ledger()
    {
        return $this->hasMany(TreasuryLedger::class);
    }

    public function sweepBatches()
    {
        return $this->hasMany(TreasurySweepBatch::class, 'to_treasury_wallet_id');
    }

    // FIX: Use BCMath comparison for 6-decimal USDT balance
    public function isBalanceLow(): bool
    {
        return MoneyService::compare(
            (string) $this->cached_usdt_balance,
            (string) $this->low_balance_alert_usdt,
            6
        ) < 0;
    }

    public static function getForChain(string $chain): self
    {
        return static::where('chain', $chain)
            ->where('is_active', true)
            ->firstOrFail();
    }
}