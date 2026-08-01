<?php
// app/Models/PayuWebhookEvent.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayuWebhookEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'uuid', 'event_type', 'payu_txn_id', 'mihpayid',
        'order_id', 'status', 'amount',
        'raw_payload', 'ip_address', 'signature_valid',
        'processed', 'processed_at', 'processing_error',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'raw_payload'      => 'array',
        'signature_valid'  => 'boolean',
        'processed'        => 'boolean',
        'processed_at'     => 'datetime',
        'created_at'       => 'datetime',
    ];

    public function markProcessed(): void
    {
        $this->update([
            'processed'    => true,
            'processed_at' => now(),
        ]);
    }
}