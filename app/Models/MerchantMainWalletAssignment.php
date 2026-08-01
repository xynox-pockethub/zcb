<?php
// app/Models/MerchantMainWalletAssignment.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantMainWalletAssignment extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'merchant_id', 'chain', 'main_wallet_id',
        'assigned_at', 'assigned_reason', 'is_active',
        'deactivated_at', 'deactivation_reason',
    ];
    protected $casts = [
        'is_active'      => 'boolean',
        'assigned_at'    => 'datetime',
        'deactivated_at' => 'datetime',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
    public function mainWallet()
    {
        return $this->belongsTo(MainWallet::class);
    }
}