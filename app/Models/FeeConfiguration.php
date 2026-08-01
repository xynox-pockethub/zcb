<?php
// app/Models/FeeConfiguration.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeConfiguration extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'flow_type',
        'platform_fee_percentage',
        'min_platform_fee',
        'max_platform_fee',
        'gas_fee_multiplier',
        'is_active',
        'updated_by',
    ];

    protected $casts = [
        'platform_fee_percentage' => 'decimal:4',
        'min_platform_fee'        => 'decimal:6',
        'max_platform_fee'        => 'decimal:6',
        'is_active'               => 'boolean',
        'updated_at'              => 'datetime',
    ];

    public static function getFor(string $flowType): self
    {
        return static::where('flow_type', $flowType)
                     ->where('is_active', true)
                     ->firstOrFail();
    }
}