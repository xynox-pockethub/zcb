<?php
// app/Models/MerchantWebhook.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantWebhook extends Model
{
    protected $fillable = [
        'merchant_id',
        'url',
        'secret',
        'on_payment_detecting',
        'on_payment_confirmed',
        'on_payment_expired',
        'on_payment_partial',
        'on_payment_late',
        'on_settlement_credited',
        'on_payout_completed',
        'on_payout_failed',
        'on_conversion_completed',
        'is_active',
        'last_success_at',
        'last_failure_at',
        'consecutive_failures',
    ];

    protected $hidden = ['secret'];

    protected $casts = [
        'on_payment_detecting'   => 'boolean',
        'on_payment_confirmed'   => 'boolean',
        'on_payment_expired'     => 'boolean',
        'on_payment_partial'     => 'boolean',
        'on_payment_late'        => 'boolean',
        'on_settlement_credited' => 'boolean',
        'on_payout_completed'    => 'boolean',
        'on_payout_failed'       => 'boolean',
        'on_conversion_completed'=> 'boolean',
        'is_active'              => 'boolean',
        'last_success_at'        => 'datetime',
        'last_failure_at'        => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function isSubscribedTo(string $event): bool
    {
        $map = [
            'payment.detecting'   => 'on_payment_detecting',
            'payment.confirmed'   => 'on_payment_confirmed',
            'payment.expired'     => 'on_payment_expired',
            'payment.partial'     => 'on_payment_partial',
            'payment.late'        => 'on_payment_late',
            'settlement.credited' => 'on_settlement_credited',
            'payout.completed'    => 'on_payout_completed',
            'payout.failed'       => 'on_payout_failed',
            'conversion.completed'=> 'on_conversion_completed',
        ];

        $field = $map[$event] ?? null;
        return $field && $this->$field;
    }

    public function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret);
    }
}