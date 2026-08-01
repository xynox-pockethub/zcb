<?php
// app/Models/MerchantBankAccount.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantBankAccount extends Model
{
    protected $fillable = [
        'merchant_id', 'label', 'account_holder_name',
        'account_number_encrypted', 'account_number_masked',
        'ifsc_code', 'bank_name', 'branch_name', 'account_type',
        'is_verified', 'verification_method', 'verified_at',
        'verified_by', 'penny_drop_reference',
        'is_primary', 'is_active',
    ];
    protected $hidden = ['account_number_encrypted'];
    protected $casts = [
        'is_verified' => 'boolean',
        'is_primary'  => 'boolean',
        'is_active'   => 'boolean',
        'verified_at' => 'datetime',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}