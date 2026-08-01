<?php
// app/Models/MerchantSettlementWallet.php

namespace App\Models;

use App\Services\MoneyService;
use Illuminate\Database\Eloquent\Model;

class MerchantSettlementWallet extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'merchant_id',
        // USDT
        'usdt_available', 'usdt_pending', 'usdt_locked',
        'usdt_total_received', 'usdt_total_withdrawn',
        'usdt_total_converted', 'usdt_total_fees_paid',
        // INR
        'inr_available', 'inr_pending', 'inr_locked',
        'inr_total_received', 'inr_total_withdrawn',
        'inr_total_converted', 'inr_total_fees_paid',
        // BNB (Feature 3)
        'bnb_available', 'bnb_pending', 'bnb_locked',
        'bnb_total_received', 'bnb_total_withdrawn', 'bnb_total_fees_paid',
        // TRX (Feature 3)
        'trx_available', 'trx_pending', 'trx_locked',
        'trx_total_received', 'trx_total_withdrawn', 'trx_total_fees_paid',
        // ETH (Feature 3)
        'eth_available', 'eth_pending', 'eth_locked',
        'eth_total_received', 'eth_total_withdrawn', 'eth_total_fees_paid',
    ];

    protected $casts = [
        'usdt_available'       => 'decimal:6',
        'usdt_pending'         => 'decimal:6',
        'usdt_locked'          => 'decimal:6',
        'inr_available'        => 'decimal:2',
        'inr_pending'          => 'decimal:2',
        'inr_locked'           => 'decimal:2',
        'usdt_total_received'  => 'decimal:6',
        'usdt_total_withdrawn' => 'decimal:6',
        'usdt_total_converted' => 'decimal:6',
        'usdt_total_fees_paid' => 'decimal:6',
        'inr_total_received'   => 'decimal:2',
        'inr_total_withdrawn'  => 'decimal:2',
        'inr_total_converted'  => 'decimal:2',
        'inr_total_fees_paid'  => 'decimal:2',
        // Native coins use high precision
        'bnb_available'        => 'decimal:18',
        'bnb_pending'          => 'decimal:18',
        'bnb_locked'           => 'decimal:18',
        'trx_available'        => 'decimal:6',
        'trx_pending'          => 'decimal:6',
        'trx_locked'           => 'decimal:6',
        'eth_available'        => 'decimal:18',
        'eth_pending'          => 'decimal:18',
        'eth_locked'           => 'decimal:18',
        'updated_at'           => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    // ─── Decimal precision per currency ───────────────────────

    public static function getDecimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'INR'  => 2,
            'USDT',
            'TRX'  => 6,
            'BNB',
            'ETH'  => 18,
            default => 6,
        };
    }

    // ─── Balance Helpers ──────────────────────────────────────

    public function hasAvailableBalance(string $currency, string|float $amount): bool
    {
        $decimals  = self::getDecimals($currency);
        $field     = strtolower($currency) . '_available';
        $available = $this->$field ?? '0';

        return MoneyService::compare(
            (string) $available,
            (string) $amount,
            $decimals
        ) >= 0;
    }

    public function getAvailable(string $currency): string
    {
        $decimals = self::getDecimals($currency);
        $field    = strtolower($currency) . '_available';
        return MoneyService::formatToDecimals($this->$field ?? '0', $decimals);
    }

    public function getPending(string $currency): string
    {
        $decimals = self::getDecimals($currency);
        $field    = strtolower($currency) . '_pending';
        return MoneyService::formatToDecimals($this->$field ?? '0', $decimals);
    }

    public function getLocked(string $currency): string
    {
        $decimals = self::getDecimals($currency);
        $field    = strtolower($currency) . '_locked';
        return MoneyService::formatToDecimals($this->$field ?? '0', $decimals);
    }
}