<?php
// app/Models/AdminAuditLog.php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class AdminAuditLog extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'admin_id', 'action', 'entity_type', 'entity_id',
        'old_values', 'new_values', 'ip_address', 'user_agent',
    ];
    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];
    public function admin()
    {
        return $this->belongsTo(AdminUser::class, 'admin_id');
    }
}