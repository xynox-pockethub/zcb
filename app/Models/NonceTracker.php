<?php
// app/Models/NonceTracker.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class NonceTracker extends Model
{
    public $timestamps = false;
    public $incrementing = true;

    protected $fillable = [
        'wallet_address',
        'chain',
        'current_nonce',
        'last_confirmed_nonce',
        'pending_nonces',
    ];

    protected $casts = [
        'pending_nonces' => 'array',
        'updated_at'     => 'datetime',
    ];

    /**
     * BUG FIX:
     * Old code used firstOrCreate() which does NOT acquire lock
     * on the newly created row — race condition under concurrency.
     *
     * Fix: Use explicit transaction + separate create + re-lock.
     * Two concurrent requests cannot both get nonce=0.
     */
    public static function getNextNonce(string $address, string $chain): int
    {
        return DB::transaction(function () use ($address, $chain) {

            // Try to lock existing row
            $tracker = static::where('wallet_address', $address)
                             ->where('chain', $chain)
                             ->lockForUpdate()
                             ->first();

            if (!$tracker) {
                // Create row — then immediately re-lock
                // (insert + select for update in same transaction)
                static::create([
                    'wallet_address'      => $address,
                    'chain'               => $chain,
                    'current_nonce'       => 0,
                    'last_confirmed_nonce'=> 0,
                ]);

                $tracker = static::where('wallet_address', $address)
                                 ->where('chain', $chain)
                                 ->lockForUpdate()
                                 ->firstOrFail();
            }

            $nonce = (int) $tracker->current_nonce;

            // Atomic update — increment by 1
            $tracker->update([
                'current_nonce' => $nonce + 1,
            ]);

            return $nonce;
        });
    }

    /**
     * Sync confirmed nonce from chain (call after tx confirmed).
     * Keeps last_confirmed_nonce accurate.
     */
    public static function confirmNonce(
        string $address,
        string $chain,
        int    $confirmedNonce
    ): void {
        static::where('wallet_address', $address)
              ->where('chain', $chain)
              ->update([
                  'last_confirmed_nonce' => $confirmedNonce,
              ]);
    }

    /**
     * Reset current_nonce to chain's confirmed value.
     * Use when you suspect local nonce is out of sync.
     */
    public static function syncFromChain(
        string $address,
        string $chain,
        int    $onChainNonce
    ): void {
        static::updateOrCreate(
            ['wallet_address' => $address, 'chain' => $chain],
            [
                'current_nonce'       => $onChainNonce,
                'last_confirmed_nonce'=> $onChainNonce,
            ]
        );
    }
}