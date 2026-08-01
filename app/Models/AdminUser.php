<?php
// app/Models/AdminUser.php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Crypt;

class AdminUser extends Authenticatable
{
    protected $fillable = [
        'uuid', 'name', 'email', 'password',
        'two_fa_enabled', 'two_fa_secret', 'recovery_codes',
        'is_active', 'last_login_at', 'last_login_ip',
    ];

    protected $hidden = [
        'password', 'two_fa_secret', 'recovery_codes',
    ];

    protected $casts = [
        'two_fa_enabled' => 'boolean',
        'is_active'      => 'boolean',
        'last_login_at'  => 'datetime',
    ];

    public function auditLogs()
    {
        return $this->hasMany(AdminAuditLog::class, 'admin_id');
    }

    public function getTwoFaSecret(): ?string
    {
        return $this->two_fa_secret
            ? Crypt::decryptString($this->two_fa_secret)
            : null;
    }

    public function setTwoFaSecretAttribute(string $value): void
    {
        $this->attributes['two_fa_secret'] = Crypt::encryptString($value);
    }

    /**
     * FIX: Use request() safely — handle CLI/queue context
     *      where request() may not exist or have no IP.
     */
    public function log(string $action, array $context = []): AdminAuditLog
    {
        $ip        = null;
        $userAgent = null;

        try {
            $ip        = request()?->ip();
            $userAgent = request()?->userAgent();
        } catch (\Throwable $e) {
            // CLI or queue context — no request available
        }

        return $this->auditLogs()->create([
            'action'      => $action,
            'entity_type' => $context['entity_type'] ?? null,
            'entity_id'   => $context['entity_id'] ?? null,
            'old_values'  => $context['old_values'] ?? null,
            'new_values'  => $context['new_values'] ?? null,
            'ip_address'  => $ip ?? '0.0.0.0',
            'user_agent'  => $userAgent,
        ]);
    }
}