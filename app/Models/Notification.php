<?php
// app/Models/Notification.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Notification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'recipient_type', 'recipient_id',
        'type', 'title', 'message', 'data',
        'reference_type', 'reference_id',
        'is_read', 'read_at',
        'email_sent', 'email_skipped',
    ];

    protected $casts = [
        'data'          => 'array',
        'is_read'       => 'boolean',
        'email_sent'    => 'boolean',
        'email_skipped' => 'boolean',
        'read_at'       => 'datetime',
        'created_at'    => 'datetime',
    ];

    // ── Create Helpers ────────────────────────────────────────

    public static function forMerchant(
        int    $merchantId,
        string $type,
        string $title,
        string $message,
        array  $data           = [],
        ?string $referenceType = null,
        ?int    $referenceId   = null,
        bool    $emailSent     = false,
        bool    $emailSkipped  = false
    ): self {
        return static::create([
            'uuid'           => Str::uuid(),
            'recipient_type' => 'merchant',
            'recipient_id'   => $merchantId,
            'type'           => $type,
            'title'          => $title,
            'message'        => $message,
            'data'           => $data,
            'reference_type' => $referenceType,
            'reference_id'   => $referenceId,
            'email_sent'     => $emailSent,
            'email_skipped'  => $emailSkipped,
        ]);
    }

    public static function forAdmin(
        int    $adminId,
        string $type,
        string $title,
        string $message,
        array  $data = []
    ): self {
        return static::create([
            'uuid'           => Str::uuid(),
            'recipient_type' => 'admin',
            'recipient_id'   => $adminId,
            'type'           => $type,
            'title'          => $title,
            'message'        => $message,
            'data'           => $data,
            'email_sent'     => true,
        ]);
    }

    // ── Scopes ────────────────────────────────────────────────

    public function scopeForMerchantUser($query, int $merchantId)
    {
        return $query->where('recipient_type', 'merchant')
                     ->where('recipient_id', $merchantId);
    }

    public function scopeForAdminUser($query, int $adminId)
    {
        return $query->where('recipient_type', 'admin')
                     ->where('recipient_id', $adminId);
    }

    public function scopeUnread($query)
    {
        return $query->where('is_read', false);
    }

    // ── Mark Read ─────────────────────────────────────────────

    public function markRead(): void
    {
        if (!$this->is_read) {
            $this->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }
    }
}