<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SettlementWalletLedger extends Model
{
    public $timestamps = false;

    protected $table = 'settlement_wallet_ledger';

    protected $fillable = [
        'merchant_id', 'currency', 'entry_type', 'amount',
        'balance_before', 'balance_after',
        'reference_type', 'reference_id', 'reference_uuid',
        'description', 'created_by',
    ];

    protected $casts = [
        'amount'         => 'decimal:6',
        'balance_before' => 'decimal:6',
        'balance_after'  => 'decimal:6',
        'created_at'     => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}