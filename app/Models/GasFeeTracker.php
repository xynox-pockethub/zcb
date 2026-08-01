<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GasFeeTracker extends Model
{
    public $timestamps = false;

    protected $table = 'gas_fee_tracker';

    protected $fillable = [
        'chain', 'native_token', 'native_token_price_usd',
        'gas_price_gwei', 'gas_limit_usdt_transfer',
        'energy_required', 'bandwidth_required', 'trx_per_energy',
        'single_hop_cost_native', 'single_hop_cost_usdt',
        'five_x_cost_native', 'five_x_cost_usdt',
    ];

    protected $casts = [
        'native_token_price_usd' => 'decimal:6',
        'single_hop_cost_native' => 'decimal:8',
        'single_hop_cost_usdt'   => 'decimal:6',
        'five_x_cost_native'     => 'decimal:8',
        'five_x_cost_usdt'       => 'decimal:6',
        'updated_at'             => 'datetime',
    ];

    public static function getForChain(string $chain): self
    {
        return static::where('chain', $chain)->firstOrFail();
    }
}