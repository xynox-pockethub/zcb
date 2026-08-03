<?php
// app/Models/MerchantSettlementTiming.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class MerchantSettlementTiming extends Model
{
    protected $table = 'merchant_settlement_timing';
    protected $fillable = [
        'merchant_id', 'currency', 'use_custom_timing', 'timing_type',
        'daily_cutoff_time', 'daily_timezone', 'weekly_day',
        'weekly_time', 'min_credit_amount', 'updated_by', 'update_reason',
    ];
    protected $casts = [
        'use_custom_timing' => 'boolean',
        'min_credit_amount' => 'decimal:6',
    ];
    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }
    public function calculateBatchWindow(Carbon $confirmedAt): Carbon
    {
        return match ($this->timing_type) {
            'instant' => $confirmedAt->copy(),
            'hourly'  => $confirmedAt->copy()->startOfHour()->addHour(),
            'daily'   => $confirmedAt->copy()
                ->setTimezone($this->daily_timezone)
                ->setTimeFromTimeString($this->daily_cutoff_time)
                ->addDay()
                ->setTimezone('UTC'),
            'weekly'  => $confirmedAt->copy()
                ->next($this->weekly_day)
                ->setTimeFromTimeString($this->weekly_time)
                ->setTimezone('UTC'),
            'manual'  => $confirmedAt->copy()->addYears(100),
            default   => $confirmedAt->copy()->startOfHour()->addHour(),
        };
    }
}