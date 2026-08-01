<?php
// app/Models/MerchantKyc.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantKyc extends Model
{
    protected $table = 'merchant_kyc';
    protected $fillable = [
        'merchant_id', 'full_name', 'date_of_birth', 'nationality',
        'business_type', 'business_registration_no',
        'gst_number', 'pan_number', 'website_url',
        'status', 'submitted_at', 'reviewed_at', 'reviewed_by',
        'rejection_reason', 'review_notes',
        'resubmission_count', 'last_resubmitted_at',
    ];
    protected $casts = [
        'submitted_at'        => 'datetime',
        'reviewed_at'         => 'datetime',
        'last_resubmitted_at' => 'datetime',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
    public function documents()
    {
        return $this->hasMany(MerchantKycDocument::class, 'kyc_id');
    }
}