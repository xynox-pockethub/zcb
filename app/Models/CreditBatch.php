<?php
// app/Models/CreditBatch.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditBatch extends Model
{
    protected $fillable = [
        'uuid', 'merchant_id', 'currency', 'batch_window',
        'timing_type', 'payment_count', 'total_amount',
        // Feature 2: hold columns
        'held_amount', 'released_amount',
        'hold_status', 'hold_reason', 'held_by', 'held_at',
        'status', 'processed_at',
        // New: persisted release context for admin manual releases
        'release_context',
    ];

    protected $casts = [
        'total_amount'    => 'decimal:6',
        'held_amount'     => 'decimal:6',
        'released_amount' => 'decimal:6',
        'batch_window'    => 'datetime',
        'processed_at'    => 'datetime',
        'held_at'         => 'datetime',
        // Cast release_context JSON to array
        'release_context' => 'array',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function creditItems()
    {
        return $this->hasMany(CreditQueue::class, 'credit_batch_id');
    }

    // ─── Hold Helpers ──────────────────────────────────────────

    public function hasHold(): bool
    {
        return in_array($this->hold_status, ['partial_hold', 'full_hold']);
    }

    public function isFullHold(): bool
    {
        return $this->hold_status === 'full_hold';
    }

    public function getNetSettlementAmount(): string
    {
        $precision = $this->currency === 'USDT' ? 6 : 2;
        return \App\Services\MoneyService::sub(
            (string) $this->total_amount,
            (string) ($this->held_amount ?? '0'),
            $precision
        );
    }
}