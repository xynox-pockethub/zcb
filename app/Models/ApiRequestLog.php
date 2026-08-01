<?php
// app/Models/ApiRequestLog.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class ApiRequestLog extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'merchant_id', 'api_key_id', 'ip_address',
        'endpoint', 'method', 'request_body',
        'response_status', 'duration_ms', 'is_rate_limited',
    ];
    protected $casts = [
        'request_body'   => 'array',
        'is_rate_limited' => 'boolean',
        'created_at'     => 'datetime',
    ];
}