<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TatumWebhookEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'subscription_id', 'event_type', 'chain',
        'address', 'tx_hash', 'amount', 'raw_payload',
        'processed', 'processed_at', 'processing_error',
    ];

    protected $casts = [
        'amount'       => 'decimal:6',
        'raw_payload'  => 'array',
        'processed'    => 'boolean',
        'processed_at' => 'datetime',
        'created_at'   => 'datetime',
    ];

    public function markProcessed(): void
    {
        $this->update([
            'processed'    => true,
            'processed_at' => now(),
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'processing_error' => $error,
        ]);
    }
}