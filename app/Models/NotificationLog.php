<?php
// app/Models/NotificationLog.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'merchant_id', 'channel', 'recipient', 'event_type',
        'subject', 'body', 'status', 'provider',
        'provider_ref', 'error_message',
    ];
    protected $casts = ['created_at' => 'datetime'];
}