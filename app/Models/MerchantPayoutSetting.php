<?php
// app/Models/MerchantPayoutSetting.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;

class MerchantPayoutSetting extends Model
{
    protected $fillable = [
        'merchant_id',
        // USDT
        'auto_approve_threshold_usdt', 'min_withdrawal_usdt',
        'max_withdrawal_usdt', 'daily_limit_usdt',
        // INR
        'auto_approve_threshold_inr', 'min_withdrawal_inr',
        'max_withdrawal_inr', 'daily_limit_inr',
        // BNB (Feature 3)
        'auto_approve_threshold_bnb', 'min_withdrawal_bnb',
        'max_withdrawal_bnb', 'daily_limit_bnb',
        // TRX (Feature 3)
        'auto_approve_threshold_trx', 'min_withdrawal_trx',
        'max_withdrawal_trx', 'daily_limit_trx',
        // ETH (Feature 3)
        'auto_approve_threshold_eth', 'min_withdrawal_eth',
        'max_withdrawal_eth', 'daily_limit_eth',
        'updated_by',
    ];

    protected $casts = [
        'auto_approve_threshold_usdt' => 'decimal:6',
        'auto_approve_threshold_inr'  => 'decimal:2',
        'min_withdrawal_usdt'         => 'decimal:6',
        'min_withdrawal_inr'          => 'decimal:2',
        'max_withdrawal_usdt'         => 'decimal:6',
        'max_withdrawal_inr'          => 'decimal:2',
        'daily_limit_usdt'            => 'decimal:6',
        'daily_limit_inr'             => 'decimal:2',
        // Native
        'auto_approve_threshold_bnb'  => 'decimal:18',
        'min_withdrawal_bnb'          => 'decimal:18',
        'max_withdrawal_bnb'          => 'decimal:18',
        'daily_limit_bnb'             => 'decimal:18',
        'auto_approve_threshold_trx'  => 'decimal:6',
        'min_withdrawal_trx'          => 'decimal:6',
        'max_withdrawal_trx'          => 'decimal:6',
        'daily_limit_trx'             => 'decimal:6',
        'auto_approve_threshold_eth'  => 'decimal:18',
        'min_withdrawal_eth'          => 'decimal:18',
        'max_withdrawal_eth'          => 'decimal:18',
        'daily_limit_eth'             => 'decimal:18',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    // ─── Decimal precision helper ─────────────────────────────

    private static function getDecimals(string $currency): int
    {
        return MerchantSettlementWallet::getDecimals($currency);
    }

    // ─── Approval Check ───────────────────────────────────────

    public function requiresApproval(string $currency, string|float $amount): bool
    {
        $decimals  = self::getDecimals($currency);
        $field     = 'auto_approve_threshold_' . strtolower($currency);
        $threshold = $this->$field ?? '0';

        return MoneyService::compare(
            (string) $amount,
            (string) $threshold,
            $decimals
        ) > 0;
    }

    // ─── Limit Validation ─────────────────────────────────────

    public function isWithinLimits(string $currency, string|float $amount): array
    {
        $decimals = self::getDecimals($currency);
        $cur      = strtolower($currency);
        $min      = $this->{"min_withdrawal_{$cur}"} ?? '0';
        $max      = $this->{"max_withdrawal_{$cur}"} ?? '999999999';

        if (MoneyService::compare((string) $amount, (string) $min, $decimals) < 0) {
            return [false, "Minimum withdrawal is " .
                MoneyService::formatToDecimals($min, $decimals) . " {$currency}"];
        }

        if (MoneyService::compare((string) $amount, (string) $max, $decimals) > 0) {
            return [false, "Maximum withdrawal is " .
                MoneyService::formatToDecimals($max, $decimals) . " {$currency}"];
        }

        return [true, null];
    }
}