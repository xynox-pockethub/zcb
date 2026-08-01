<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformProfitTracker extends Model
{
    public $timestamps = false;

    protected $table = 'platform_profit_tracker';

    protected $fillable = [
        'uuid', 'service_type', 'profit_type', 'currency', 'amount',
        'merchant_id', 'reference_type', 'reference_id',
        'physical_location', 'main_wallet_id', 'treasury_wallet_id',
        'chain', 'swept_to_treasury', 'swept_at', 'sweep_batch_id',
    ];

    protected $casts = [
        'amount'    => 'decimal:6',
        'created_at'=> 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}