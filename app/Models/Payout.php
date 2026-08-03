<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payout extends Model
{
    protected $fillable = [
        'uuid', 'merchant_id', 'initiated_by', 'currency',
        'gross_amount', 'gas_fee', 'net_amount',
        'chain', 'to_wallet_address', 'withdrawal_address_id',
        'from_main_wallet_id', 'bank_account_id', 'conversion_id',
        'inr_provider', 'indpay_order_id', 'indpay_utr', 'indpay_txn_id',
        'indpay_raw_response', 'provider_verified_at',
        'status', 'failure_reason', 'retry_count', 'max_retries',
        'next_retry_at', 'requires_approval',
        'approved_by', 'approved_at',
        'rejected_by', 'rejection_reason',
        'two_fa_verified', 'two_fa_verified_at', 'completed_at',
    ];

    protected $casts = [
        'gross_amount'      => 'decimal:6',
        'gas_fee'           => 'decimal:6',
        'net_amount'        => 'decimal:6',
        'requires_approval' => 'boolean',
        'two_fa_verified'   => 'boolean',
        'approved_at'       => 'datetime',
        'two_fa_verified_at'=> 'datetime',
        'completed_at'      => 'datetime',
        'next_retry_at'     => 'datetime',
        'indpay_raw_response' => 'array',
        'provider_verified_at' => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function withdrawalAddress()
    {
        return $this->belongsTo(MerchantWithdrawalAddress::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(MerchantBankAccount::class);
    }

    public function mainWallet()
    {
        return $this->belongsTo(MainWallet::class, 'from_main_wallet_id');
    }

    public function blockchainTransaction()
    {
        return $this->hasOne(BlockchainTransaction::class)
            ->where('tx_type', 'payout_to_merchant');
    }

    public function blockchainTransactions()
    {
        return $this->hasMany(BlockchainTransaction::class);
    }
}