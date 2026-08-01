<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlockchainTransaction extends Model
{
    protected $fillable = [
        'uuid', 'payment_order_id', 'payout_id', 'conversion_id',
        'treasury_sweep_batch_id', 'merchant_id',
        'tx_type', 'chain', 'token',
        'from_address', 'to_address', 'amount',
        'gas_cost_native', 'gas_cost_usdt',
        'tx_hash', 'kms_tx_ref', 'block_number',
        'confirmations', 'required_confirmations',
        'status', 'error_message', 'retry_count', 'confirmed_at',
    ];

    protected $casts = [
        'amount'         => 'decimal:8',
        'gas_cost_native'=> 'decimal:8',
        'gas_cost_usdt'  => 'decimal:6',
        'confirmed_at'   => 'datetime',
    ];

    public function paymentOrder()
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function payout()
    {
        return $this->belongsTo(Payout::class);
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}