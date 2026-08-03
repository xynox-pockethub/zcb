<?php

namespace App\Services;

use App\Models\MerchantAssetBalance;
use App\Models\MerchantAssetLedgerEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Asset/chain-aware ledger for all new custody flows. */
class AssetLedgerService
{
    public const ASSETS = [
        'USDT:ERC20' => ['asset' => 'USDT', 'chain' => 'ERC20', 'decimals' => 6],
        'USDT:BEP20' => ['asset' => 'USDT', 'chain' => 'BEP20', 'decimals' => 6],
        'USDT:TRC20' => ['asset' => 'USDT', 'chain' => 'TRC20', 'decimals' => 6],
        'ETH:ERC20'  => ['asset' => 'ETH',  'chain' => 'ERC20', 'decimals' => 18],
        'BNB:BEP20'  => ['asset' => 'BNB',  'chain' => 'BEP20', 'decimals' => 18],
        'TRX:TRC20'  => ['asset' => 'TRX',  'chain' => 'TRC20', 'decimals' => 6],
        'INR'        => ['asset' => 'INR',  'chain' => null,    'decimals' => 2],
    ];

    public function assetKey(string $asset, ?string $chain = null): string
    {
        $asset = strtoupper($asset); $chain = $chain ? strtoupper($chain) : null;
        $key = $chain ? "{$asset}:{$chain}" : $asset;
        if (!isset(self::ASSETS[$key])) throw new \InvalidArgumentException("Unsupported asset/chain {$key}");
        return $key;
    }

    public function credit(int $merchantId, string $assetKey, string $amount, string $entryType, string $referenceType, ?int $referenceId, string $idempotencyKey, ?string $referenceUuid = null, ?string $description = null): MerchantAssetBalance
    {
        return $this->post($merchantId, $assetKey, $amount, 'credit', $entryType, $referenceType, $referenceId, $idempotencyKey, $referenceUuid, $description);
    }

    public function debit(int $merchantId, string $assetKey, string $amount, string $entryType, string $referenceType, ?int $referenceId, string $idempotencyKey, ?string $referenceUuid = null, ?string $description = null): MerchantAssetBalance
    {
        return $this->post($merchantId, $assetKey, $amount, 'debit', $entryType, $referenceType, $referenceId, $idempotencyKey, $referenceUuid, $description);
    }

    private function post(int $merchantId, string $assetKey, string $amount, string $direction, string $entryType, string $referenceType, ?int $referenceId, string $idempotencyKey, ?string $referenceUuid, ?string $description): MerchantAssetBalance
    {
        $definition = self::ASSETS[$assetKey] ?? throw new \InvalidArgumentException("Unsupported asset key {$assetKey}");
        $decimals = $definition['decimals'];
        $amount = MoneyService::formatToDecimals($amount, $decimals);
        if (bccomp($amount, '0', $decimals) <= 0) throw new \InvalidArgumentException('Ledger amount must be positive');

        return DB::transaction(function () use ($merchantId, $assetKey, $definition, $decimals, $amount, $direction, $entryType, $referenceType, $referenceId, $idempotencyKey, $referenceUuid, $description) {
            $existing = MerchantAssetLedgerEntry::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) return MerchantAssetBalance::findOrFail($existing->merchant_asset_balance_id);

            $balance = MerchantAssetBalance::firstOrCreate(
                ['merchant_id' => $merchantId, 'asset_key' => $assetKey],
                $definition + ['merchant_id' => $merchantId, 'asset_key' => $assetKey]
            );
            $balance = MerchantAssetBalance::whereKey($balance->id)->lockForUpdate()->firstOrFail();
            $before = MoneyService::formatToDecimals($balance->available, $decimals);
            if ($direction === 'debit' && bccomp($before, $amount, $decimals) < 0) throw new \InvalidArgumentException("Insufficient {$assetKey} balance");
            $after = $direction === 'credit' ? MoneyService::add($before, $amount, $decimals) : MoneyService::sub($before, $amount, $decimals);
            $balance->update([
                'available' => $after,
                'total_received' => $direction === 'credit' ? MoneyService::add($balance->total_received, $amount, $decimals) : $balance->total_received,
            ]);
            MerchantAssetLedgerEntry::create([
                'uuid' => Str::uuid(), 'merchant_id' => $merchantId, 'merchant_asset_balance_id' => $balance->id,
                'asset_key' => $assetKey, 'entry_type' => $entryType, 'direction' => $direction, 'amount' => $amount,
                'available_before' => $before, 'available_after' => $after, 'reference_type' => $referenceType,
                'reference_id' => $referenceId, 'reference_uuid' => $referenceUuid,
                'idempotency_key' => $idempotencyKey, 'description' => $description,
            ]);
            return $balance->fresh();
        });
    }
}
