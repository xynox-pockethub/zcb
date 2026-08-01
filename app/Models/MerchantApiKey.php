<?php
// app/Models/MerchantApiKey.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MerchantApiKey extends Model
{
    protected $fillable = [
        'merchant_id',
        'label',
        'api_key',
        'api_secret_encrypted',
        'api_secret_preview',
        'can_create_payment',
        'can_read_payment',
        'can_read_balance',
        'allowed_ips',
        'allowed_origins',
        'is_active',
        'last_used_at',
        'last_used_ip',
        'expires_at',
        'version',
        'rotated_at',
        'rotated_by',
    ];

    protected $hidden = [
        'api_secret_encrypted',
    ];

    protected $casts = [
        'can_create_payment' => 'boolean',
        'can_read_payment'   => 'boolean',
        'can_read_balance'   => 'boolean',
        'allowed_ips'        => 'array',
        'allowed_origins'    => 'array',
        'is_active'          => 'boolean',
        'last_used_at'       => 'datetime',
        'expires_at'         => 'datetime',
        'rotated_at'         => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function isExpired(): bool
    {
        return !is_null($this->expires_at) && $this->expires_at->isPast();
    }

    public function isIpAllowed(string $ip): bool
    {
        if (empty($this->allowed_ips)) {
            return true;
        }
        return in_array($ip, $this->allowed_ips);
    }

    public function markUsed(string $ip): void
    {
        $this->updateQuietly([
            'last_used_at' => now(),
            'last_used_ip' => $ip,
        ]);
    }

    public function getDecryptedSecret(): string
    {
        return decrypt($this->api_secret_encrypted);
    }
}