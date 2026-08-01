<?php
// app/Models/InrTransaction.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class InrTransaction extends Model
{
    protected $fillable = [
        'uuid', 'payment_order_id', 'payout_id', 'merchant_id',
        'tx_type', 'payu_order_id', 'payu_payment_id',
        'payu_transaction_id', 'payu_transfer_id', 'payu_raw_response',
        'amount', 'gateway_fee', 'gst_on_fee', 'net_amount',
        'payment_method', 'upi_id', 'bank_reference',
        'card_last_four', 'card_network', 'bank_account_id',
        'status', 'failure_reason', 'retry_count', 'completed_at',
    ];
    protected $casts = [
        'amount'            => 'decimal:2',
        'gateway_fee'       => 'decimal:2',
        'gst_on_fee'        => 'decimal:2',
        'net_amount'        => 'decimal:2',
        'payu_raw_response' => 'array',
        'completed_at'      => 'datetime',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
    public function paymentOrder()
    {
        return $this->belongsTo(PaymentOrder::class);
    }
}