<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeLedger extends Model
{
    public $timestamps = false;

    protected $table = 'fee_ledger';

    protected $fillable = [
        'uuid', 'fee_type', 'currency', 'amount',
        'reference_type', 'reference_id', 'merchant_id',
        'chain', 'main_wallet_id',
        'swept_to_treasury', 'swept_at', 'sweep_batch_id',
    ];

    protected $casts = [
        'amount'    => 'decimal:6',
        'swept_at'  => 'datetime',
        'created_at'=> 'datetime',
        'swept_to_treasury' => 'boolean',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}