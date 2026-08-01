<?php
// app/Models/SettlementTimingDefault.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class SettlementTimingDefault extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'currency', 'timing_type', 'daily_cutoff_time',
        'daily_timezone', 'weekly_day', 'weekly_time',
        'min_credit_amount_usdt', 'min_credit_amount_inr',
        'is_active', 'updated_by',
    ];
    protected $casts = [
        'is_active'  => 'boolean',
        'updated_at' => 'datetime',
    ];
    public static function getFor(string $currency): self
    {
        return static::where('currency', $currency)
            ->where('is_active', true)
            ->firstOrFail();
    }
}