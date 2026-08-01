<?php
// app/Models/MerchantEmailVerification.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantEmailVerification extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'merchant_id', 'token', 'expires_at', 'verified_at',
    ];
    protected $casts = [
        'expires_at'  => 'datetime',
        'verified_at' => 'datetime',
        'created_at'  => 'datetime',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}