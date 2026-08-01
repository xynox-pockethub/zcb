<?php
// app/Models/MerchantKycDocument.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class MerchantKycDocument extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'merchant_id', 'kyc_id', 'document_type',
        'original_name', 'file_path', 'file_hash',
        'file_size', 'mime_type', 'status',
        'rejection_reason', 'reviewed_by', 'reviewed_at',
    ];
    protected $casts = [
        'reviewed_at' => 'datetime',
        'created_at'  => 'datetime',
    ];
    public function kyc()
    {
        return $this->belongsTo(MerchantKyc::class, 'kyc_id');
    }
}