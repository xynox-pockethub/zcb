<?php
// app/Models/InrPool.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;

class InrPool extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'available_balance',
        'reserved_balance',
        'total_credited',
        'total_debited',
        'low_balance_alert',
    ];

    protected $casts = [
        'available_balance' => 'decimal:2',
        'reserved_balance'  => 'decimal:2',
        'total_credited'    => 'decimal:2',
        'total_debited'     => 'decimal:2',
        'low_balance_alert' => 'decimal:2',
        'updated_at'        => 'datetime',
    ];

    public static function getInstance(): self
    {
        return static::lockForUpdate()->firstOrFail();
    }

    // FIX: Use BCMath comparison instead of raw float comparison
    public function hasEnough(string|float $amount): bool
    {
        return MoneyService::compare(
            (string) $this->available_balance,
            (string) $amount,
            2
        ) >= 0;
    }

    // FIX: Use BCMath comparison
    public function isLow(): bool
    {
        return MoneyService::compare(
            (string) $this->available_balance,
            (string) $this->low_balance_alert,
            2
        ) < 0;
    }
}