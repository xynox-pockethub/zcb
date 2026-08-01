<?php
// app/Models/MainWallet.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class MainWallet extends Model
{
    protected $fillable = [
        'uuid', 'label', 'chain', 'native_token',
        'address', 'tatum_signature_id', 'signature_type',
        'assigned_merchant_count', 'max_merchant_capacity',
        'pending_sweep_in_count', 'pending_payout_count',
        'cached_usdt_balance', 'cached_native_balance',
        'balance_updated_at', 'low_native_balance_alert',
        'fee_sweep_threshold_usdt', 'status', 'priority',
        'last_used_at',
    ];

    protected $hidden = ['tatum_signature_id'];

    protected $casts = [
        'cached_usdt_balance'   => 'decimal:6',
        'cached_native_balance' => 'decimal:8',
        'balance_updated_at'    => 'datetime',
        'last_used_at'          => 'datetime',
    ];

    public function merchantAssignments()
    {
        return $this->hasMany(MerchantMainWalletAssignment::class);
    }

    public function depositAddresses()
    {
        return $this->hasMany(HdDepositAddress::class);
    }

    public function payouts()
    {
        return $this->hasMany(Payout::class, 'from_main_wallet_id');
    }

    public static function getLeastLoaded(string $chain): self
    {
        return static::where('chain', $chain)
            ->where('status', 'active')
            ->whereColumn('assigned_merchant_count', '<', 'max_merchant_capacity')
            ->orderBy('assigned_merchant_count', 'asc')
            ->orderBy('pending_sweep_in_count', 'asc')
            ->orderBy('priority', 'desc')
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function hasCapacity(): bool
    {
        return $this->assigned_merchant_count < $this->max_merchant_capacity;
    }

    // FIX: Use BCMath comparison for 8-decimal native balance
    public function isNativeBalanceLow(): bool
    {
        return MoneyService::compare(
            (string) $this->cached_native_balance,
            (string) $this->low_native_balance_alert,
            8
        ) < 0;
    }

    public function shouldSweepFees(): bool
    {
        $unswept = $this->getUnsweptFeesAmount();
        return MoneyService::compare(
            $unswept,
            (string) $this->fee_sweep_threshold_usdt,
            6
        ) >= 0;
    }

    public function getUnsweptFeesAmount(): string
    {
        // FIX: Use DB SUM instead of loading all rows into PHP memory
        $total = FeeLedger::where('main_wallet_id', $this->id)
            ->where('swept_to_treasury', false)
            ->where('currency', 'USDT')
            ->sum('amount');

        return MoneyService::formatToDecimals((string) ($total ?? '0'), 6);
    }
}