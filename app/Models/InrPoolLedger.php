<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InrPoolLedger extends Model
{
    public $timestamps = false;

    protected $table = 'inr_pool_ledger';

    protected $fillable = [
        'entry_type', 'amount', 'balance_before', 'balance_after',
        'reference_type', 'reference_id', 'merchant_id',
        'description', 'created_by',
    ];

    protected $casts = [
        'amount'         => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after'  => 'decimal:2',
        'created_at'     => 'datetime',
    ];
}