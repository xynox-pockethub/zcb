<?php
// app/Models/ConversionRate.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversionRate extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'pair',
        'mid_rate',
        'buy_rate',
        'sell_rate',
        'spread_percentage',
        'source',
        'is_active',
        'valid_from',
        'valid_until',
    ];

    protected $casts = [
        'mid_rate'         => 'decimal:6',
        'buy_rate'         => 'decimal:6',
        'sell_rate'        => 'decimal:6',
        'spread_percentage'=> 'decimal:4',
        'is_active'        => 'boolean',
        'valid_from'       => 'datetime',
        'valid_until'      => 'datetime',
        'created_at'       => 'datetime',
    ];

    public static function getActive(): self
    {
        return static::where('pair', 'USDT_INR')
                     ->where('is_active', true)
                     ->latest('valid_from')
                     ->firstOrFail();
    }

    public function deactivate(): void
    {
        $this->update([
            'is_active'   => false,
            'valid_until' => now(),
        ]);
    }
}