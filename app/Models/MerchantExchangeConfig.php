<?php
// app/Models/MerchantExchangeConfig.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantExchangeConfig extends Model
{
    protected $fillable = [
        'merchant_id',
        // USDT → INR
        'usdt_to_inr_enabled', 'usdt_to_inr_rate_offset', 'usdt_to_inr_spread_pct',
        'usdt_to_inr_fee_type', 'usdt_to_inr_fee_percentage', 'usdt_to_inr_fee_fixed',
        'usdt_to_inr_fee_deduct_from', 'usdt_to_inr_min_amount', 'usdt_to_inr_settlement_mode',
        // INR → USDT
        'inr_to_usdt_enabled', 'inr_to_usdt_rate_offset', 'inr_to_usdt_spread_pct',
        'inr_to_usdt_fee_type', 'inr_to_usdt_fee_percentage', 'inr_to_usdt_fee_fixed',
        'inr_to_usdt_fee_deduct_from', 'inr_to_usdt_min_amount',
        // BNB → INR
        'bnb_to_inr_enabled', 'bnb_to_inr_rate_offset', 'bnb_to_inr_spread_pct',
        'bnb_to_inr_fee_type', 'bnb_to_inr_fee_percentage', 'bnb_to_inr_fee_fixed',
        'bnb_to_inr_fee_deduct_from', 'bnb_to_inr_min_amount',
        // TRX → INR
        'trx_to_inr_enabled', 'trx_to_inr_rate_offset', 'trx_to_inr_spread_pct',
        'trx_to_inr_fee_type', 'trx_to_inr_fee_percentage', 'trx_to_inr_fee_fixed',
        'trx_to_inr_fee_deduct_from', 'trx_to_inr_min_amount',
        // ETH → INR
        'eth_to_inr_enabled', 'eth_to_inr_rate_offset', 'eth_to_inr_spread_pct',
        'eth_to_inr_fee_type', 'eth_to_inr_fee_percentage', 'eth_to_inr_fee_fixed',
        'eth_to_inr_fee_deduct_from', 'eth_to_inr_min_amount',
        // INR → BNB
        'inr_to_bnb_enabled', 'inr_to_bnb_rate_offset', 'inr_to_bnb_spread_pct',
        'inr_to_bnb_fee_type', 'inr_to_bnb_fee_percentage', 'inr_to_bnb_fee_fixed',
        'inr_to_bnb_fee_deduct_from', 'inr_to_bnb_min_amount',
        // INR → TRX
        'inr_to_trx_enabled', 'inr_to_trx_rate_offset', 'inr_to_trx_spread_pct',
        'inr_to_trx_fee_type', 'inr_to_trx_fee_percentage', 'inr_to_trx_fee_fixed',
        'inr_to_trx_fee_deduct_from', 'inr_to_trx_min_amount',
        // INR → ETH
        'inr_to_eth_enabled', 'inr_to_eth_rate_offset', 'inr_to_eth_spread_pct',
        'inr_to_eth_fee_type', 'inr_to_eth_fee_percentage', 'inr_to_eth_fee_fixed',
        'inr_to_eth_fee_deduct_from', 'inr_to_eth_min_amount',
        'updated_by',
    ];

    protected $casts = [
        'usdt_to_inr_enabled'        => 'boolean',
        'inr_to_usdt_enabled'        => 'boolean',
        'bnb_to_inr_enabled'         => 'boolean',
        'trx_to_inr_enabled'         => 'boolean',
        'eth_to_inr_enabled'         => 'boolean',
        'inr_to_bnb_enabled'         => 'boolean',
        'inr_to_trx_enabled'         => 'boolean',
        'inr_to_eth_enabled'         => 'boolean',
        // Decimal casts
        'usdt_to_inr_rate_offset'    => 'decimal:6',
        'usdt_to_inr_spread_pct'     => 'decimal:4',
        'usdt_to_inr_fee_percentage' => 'decimal:4',
        'usdt_to_inr_fee_fixed'      => 'decimal:6',
        'usdt_to_inr_min_amount'     => 'decimal:6',
        'inr_to_usdt_rate_offset'    => 'decimal:6',
        'inr_to_usdt_spread_pct'     => 'decimal:4',
        'inr_to_usdt_fee_percentage' => 'decimal:4',
        'inr_to_usdt_fee_fixed'      => 'decimal:6',
        'inr_to_usdt_min_amount'     => 'decimal:2',
        'bnb_to_inr_rate_offset'     => 'decimal:6',
        'bnb_to_inr_spread_pct'      => 'decimal:4',
        'bnb_to_inr_fee_percentage'  => 'decimal:4',
        'bnb_to_inr_fee_fixed'       => 'decimal:2',
        'bnb_to_inr_min_amount'      => 'decimal:18',
        'trx_to_inr_rate_offset'     => 'decimal:6',
        'trx_to_inr_spread_pct'      => 'decimal:4',
        'trx_to_inr_fee_percentage'  => 'decimal:4',
        'trx_to_inr_fee_fixed'       => 'decimal:2',
        'trx_to_inr_min_amount'      => 'decimal:6',
        'eth_to_inr_rate_offset'     => 'decimal:6',
        'eth_to_inr_spread_pct'      => 'decimal:4',
        'eth_to_inr_fee_percentage'  => 'decimal:4',
        'eth_to_inr_fee_fixed'       => 'decimal:2',
        'eth_to_inr_min_amount'      => 'decimal:18',
        'inr_to_bnb_rate_offset'     => 'decimal:6',
        'inr_to_bnb_spread_pct'      => 'decimal:4',
        'inr_to_bnb_fee_percentage'  => 'decimal:4',
        'inr_to_bnb_fee_fixed'       => 'decimal:2',
        'inr_to_bnb_min_amount'      => 'decimal:2',
        'inr_to_trx_rate_offset'     => 'decimal:6',
        'inr_to_trx_spread_pct'      => 'decimal:4',
        'inr_to_trx_fee_percentage'  => 'decimal:4',
        'inr_to_trx_fee_fixed'       => 'decimal:2',
        'inr_to_trx_min_amount'      => 'decimal:2',
        'inr_to_eth_rate_offset'     => 'decimal:6',
        'inr_to_eth_spread_pct'      => 'decimal:4',
        'inr_to_eth_fee_percentage'  => 'decimal:4',
        'inr_to_eth_fee_fixed'       => 'decimal:2',
        'inr_to_eth_min_amount'      => 'decimal:2',
    ];

    // All supported directions
    public const SUPPORTED_DIRECTIONS = [
        'usdt_to_inr', 'inr_to_usdt',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function getConfigFor(string $direction): array
    {
        if (!in_array($direction, self::SUPPORTED_DIRECTIONS)) {
            throw new \InvalidArgumentException("Unsupported exchange direction: {$direction}");
        }

        $prefix = $direction;

        return [
            'enabled'        => (bool) ($this->{"{$prefix}_enabled"} ?? true),
            'rate_offset'    => (string) ($this->{"{$prefix}_rate_offset"} ?? '0'),
            'spread_pct'     => (string) ($this->{"{$prefix}_spread_pct"} ?? '0.5'),
            'fee_type'       => $this->{"{$prefix}_fee_type"} ?? 'percentage',
            'fee_percentage' => (string) ($this->{"{$prefix}_fee_percentage"} ?? '0.5'),
            'fee_fixed'      => (string) ($this->{"{$prefix}_fee_fixed"} ?? '0'),
            'fee_deduct_from'=> $this->{"{$prefix}_fee_deduct_from"} ?? 'output',
            'min_amount'     => (string) ($this->{"{$prefix}_min_amount"} ?? '0'),
            'settlement_mode'=> $direction === 'usdt_to_inr'
                ? ($this->usdt_to_inr_settlement_mode ?? 'instant_pay')
                : null,
        ];
    }

    public function getEnabledDirections(): array
    {
        $enabled = [];
        foreach (self::SUPPORTED_DIRECTIONS as $direction) {
            $field = "{$direction}_enabled";
            if ($this->$field ?? true) {
                $enabled[] = $direction;
            }
        }
        return $enabled;
    }
}