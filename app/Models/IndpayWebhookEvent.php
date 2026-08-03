<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IndpayWebhookEvent extends Model
{
    protected $fillable = [
        'uuid', 'provider_order_id', 'provider_txn_id', 'status',
        'payload', 'source_ip', 'received_at', 'processed_at', 'processing_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
