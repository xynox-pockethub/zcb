<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TreasuryLedger extends Model
{
    public $timestamps = false;

    protected $table = 'treasury_ledger';

    protected $fillable = [
        'treasury_wallet_id', 'chain', 'entry_type', 'amount',
        'balance_before', 'balance_after',
        'reference_type', 'reference_id', 'tx_hash',
        'description', 'created_by',
    ];

    protected $casts = [
        'amount'         => 'decimal:6',
        'balance_before' => 'decimal:6',
        'balance_after'  => 'decimal:6',
        'created_at'     => 'datetime',
    ];

    public function treasuryWallet()
    {
        return $this->belongsTo(TreasuryWallet::class);
    }
}