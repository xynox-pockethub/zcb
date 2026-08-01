<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditQueue extends Model
{
    protected $fillable = [
        'uuid', 'merchant_id', 'payment_order_id', 'currency',
        'amount', 'payment_confirmed_at', 'credit_after',
        'batch_window', 'timing_type', 'timing_config',
        'status', 'credited_at', 'credit_batch_id',
        'hold_reason', 'held_by',
    ];

    protected $casts = [
        'amount'               => 'decimal:6',
        'timing_config'        => 'array',
        'payment_confirmed_at' => 'datetime',
        'credit_after'         => 'datetime',
        'batch_window'         => 'datetime',
        'credited_at'          => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function paymentOrder()
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function creditBatch()
    {
        return $this->belongsTo(CreditBatch::class);
    }
}