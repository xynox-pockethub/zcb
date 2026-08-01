<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TreasurySweepBatch extends Model
{
    protected $fillable = [
        'uuid', 'chain', 'from_main_wallet_id', 'to_treasury_wallet_id',
        'total_fees_usdt', 'fee_entry_count',
        'customer_gas_fees', 'merchant_platform_fees', 'conversion_fees_usdt',
        'tx_hash', 'status', 'error_message', 'retry_count', 'completed_at',
    ];

    protected $casts = [
        'total_fees_usdt'       => 'decimal:6',
        'customer_gas_fees'     => 'decimal:6',
        'merchant_platform_fees'=> 'decimal:6',
        'conversion_fees_usdt'  => 'decimal:6',
        'completed_at'          => 'datetime',
    ];

    public function mainWallet()
    {
        return $this->belongsTo(MainWallet::class, 'from_main_wallet_id');
    }

    public function treasuryWallet()
    {
        return $this->belongsTo(TreasuryWallet::class, 'to_treasury_wallet_id');
    }
}