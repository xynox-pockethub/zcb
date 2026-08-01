<?php
// app/Models/MerchantNotificationPreference.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantNotificationPreference extends Model
{
    protected $fillable = [
        'merchant_id',
        'email_payment_received',
        'email_settlement_credited',
        'email_payout_completed',
        'email_payout_failed',
        'email_conversion_completed',
        'email_kyc_update',
        'email_security_alert',
        'email_low_balance',
        'email_welcome',
        'email_kyc_submitted',
    ];

    protected $casts = [
        'email_payment_received'     => 'boolean',
        'email_settlement_credited'  => 'boolean',
        'email_payout_completed'     => 'boolean',
        'email_payout_failed'        => 'boolean',
        'email_conversion_completed' => 'boolean',
        'email_kyc_update'           => 'boolean',
        'email_security_alert'       => 'boolean',
        'email_low_balance'          => 'boolean',
        'email_welcome'              => 'boolean',
        'email_kyc_submitted'        => 'boolean',
    ];

    // Mandatory notifications — ALWAYS sent regardless of preferences
    public const MANDATORY_TYPES = [
        'email_verification',   // OTP
        'password_reset',       // Password reset link
        'new_ip_login',         // Security: new IP detected
        'api_key_rotated',      // Security: API key changed
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    /**
     * Check if merchant wants email for this event type.
     * Mandatory events always return true.
     */
    public function wantsEmail(string $event): bool
    {
        // Mandatory — always send
        if (in_array($event, self::MANDATORY_TYPES)) {
            return true;
        }

        $map = [
            'payment_received'     => 'email_payment_received',
            'settlement_credited'  => 'email_settlement_credited',
            'payout_completed'     => 'email_payout_completed',
            'payout_failed'        => 'email_payout_failed',
            'conversion_completed' => 'email_conversion_completed',
            'kyc_update'           => 'email_kyc_update',
            'security_alert'       => 'email_security_alert',
            'low_balance'          => 'email_low_balance',
            'welcome'              => 'email_welcome',
            'kyc_submitted'        => 'email_kyc_submitted',
        ];

        $field = $map[$event] ?? null;
        return $field ? (bool) $this->$field : true;
    }
}