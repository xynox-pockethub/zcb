<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HdDepositAddress extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'payment_order_id', 'merchant_id', 'main_wallet_id',
        'chain', 'address', 'hd_index', 'master_key_id',
        'tatum_subscription_id', 'status', 'deactivated_at',
    ];

    protected $casts = [
        'deactivated_at' => 'datetime',
        'created_at'     => 'datetime',
    ];

    public function paymentOrder()
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function mainWallet()
    {
        return $this->belongsTo(MainWallet::class);
    }

    public function masterKey()
    {
        return $this->belongsTo(HdWalletMasterKey::class, 'master_key_id');
    }

    public function deactivate(): void
    {
        $this->update([
            'status'         => 'swept',
            'deactivated_at' => now(),
        ]);
    }
}