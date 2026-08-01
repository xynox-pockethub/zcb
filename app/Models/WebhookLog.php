<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'merchant_id', 'event_type', 'reference_type', 'reference_id',
        'url', 'signature', 'request_body',
        'response_status', 'response_body',
        'status', 'attempt_number', 'next_retry_at',
    ];

    protected $casts = [
        'request_body'  => 'array',
        'next_retry_at' => 'datetime',
        'created_at'    => 'datetime',
    ];

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function markSuccess(int $statusCode, ?string $body): void
    {
        $this->update([
            'response_status' => $statusCode,
            'response_body'   => $body ? substr($body, 0, 2000) : null,
            'status'          => 'success',
        ]);
    }

    public function markFailed(?int $statusCode, ?string $body): void
    {
        $this->update([
            'response_status' => $statusCode,
            'response_body'   => $body ? substr($body, 0, 2000) : null,
            'status'          => 'failed',
        ]);
    }
}