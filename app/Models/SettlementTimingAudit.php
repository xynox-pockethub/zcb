<?php
// app/Models/SettlementTimingAudit.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class SettlementTimingAudit extends Model
{
    public $timestamps = false;
    protected $table = 'settlement_timing_audit';
    protected $fillable = [
        'merchant_id', 'currency', 'changed_by', 'change_reason',
        'old_use_custom', 'old_timing_type', 'old_daily_cutoff',
        'old_weekly_day', 'old_weekly_time',
        'new_use_custom', 'new_timing_type', 'new_daily_cutoff',
        'new_weekly_day', 'new_weekly_time',
    ];
    protected $casts = ['created_at' => 'datetime'];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
}