<?php
// app/Models/MerchantLoginHistory.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantLoginHistory extends Model
{
    public $timestamps = false;
    protected $table = 'merchant_login_history';
    protected $fillable = [
        'merchant_id', 'ip_address', 'user_agent',
        'country', 'city', 'status', 'failure_reason',
    ];
    protected $casts = ['created_at' => 'datetime'];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}