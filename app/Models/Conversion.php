<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversion extends Model
{
    protected $fillable = [
        'uuid', 'merchant_id', 'from_currency', 'to_currency',
        'from_amount', 'to_amount', 'market_mid_rate',
        'rate_offset', 'spread_percentage', 'effective_rate',
        'rate_locked_at', 'rate_source',
        'fee_type', 'fee_percentage', 'fee_fixed_amount',
        'fee_currency', 'fee_amount', 'fee_deduct_from',
        'spread_profit_amount', 'status', 'failure_reason',
        'completed_at', 'two_fa_verified', 'two_fa_verified_at',
        'payout_mode', 'payout_status', 'payout_reference', 'payout_notes', 'payout_settled_at',
    ];

    protected $casts = [
        'from_amount'         => 'decimal:6',
        'to_amount'           => 'decimal:6',
        'market_mid_rate'     => 'decimal:6',
        'rate_offset'         => 'decimal:6',
        'spread_percentage'   => 'decimal:4',
        'effective_rate'      => 'decimal:6',
        'fee_percentage'      => 'decimal:4',
        'fee_fixed_amount'    => 'decimal:6',
        'fee_amount'          => 'decimal:6',
        'spread_profit_amount'=> 'decimal:6',
        'rate_locked_at'      => 'datetime',
        'completed_at'        => 'datetime',
        'two_fa_verified'     => 'boolean',
        'two_fa_verified_at'  => 'datetime',
        'payout_settled_at'   => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}