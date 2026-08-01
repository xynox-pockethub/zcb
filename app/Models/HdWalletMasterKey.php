<?php
// app/Models/HdWalletMasterKey.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class HdWalletMasterKey extends Model
{
    protected $fillable = [
        'chain',
        'xpub',
        'tatum_signature_id',
        'signature_type',
        'current_index',
        'is_active',
    ];

    protected $hidden = ['xpub', 'tatum_signature_id'];

    protected $casts = [
        'is_active'     => 'boolean',
        'current_index' => 'integer',
    ];

    public function depositAddresses()
    {
        return $this->hasMany(HdDepositAddress::class, 'master_key_id');
    }

    public static function getActiveForChain(string $chain): self
    {
        return static::where('chain', $chain)
                     ->where('is_active', true)
                     ->lockForUpdate()
                     ->firstOrFail();
    }

    /**
     * BUG FIX:
     * Old code did two separate operations:
     *   $index = $this->current_index;
     *   $this->increment('current_index');
     * These are NOT atomic — concurrent requests can get same index.
     *
     * Fix: Use raw DB update with WHERE clause to get current value
     * and increment in one atomic operation.
     */
    public function getAndIncrementIndex(): int
    {
        // Must be called inside a transaction with lockForUpdate()
        // which is guaranteed by WalletService::generateDepositAddress()

        // Re-read fresh value from DB (row is locked by caller)
        $fresh = DB::table('hd_wallet_master_keys')
            ->where('id', $this->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if (!$fresh) {
            throw new \RuntimeException(
                "HD master key #{$this->id} not found or inactive"
            );
        }

        $currentIndex = (int) $fresh->current_index;

        // Atomic increment
        DB::table('hd_wallet_master_keys')
            ->where('id', $this->id)
            ->update(['current_index' => $currentIndex + 1]);

        // Refresh local model
        $this->current_index = $currentIndex + 1;

        return $currentIndex;
    }
}