<?php
// app/Services/WalletService.php

namespace App\Services;

use App\Models\GasFeeTracker;
use App\Models\HdDepositAddress;
use App\Models\HdWalletMasterKey;
use App\Models\MainWallet;
use App\Models\Merchant;
use App\Models\MerchantMainWalletAssignment;
use App\Models\NonceTracker;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WalletService
{
    public function __construct(
        private TatumService $tatum
    ) {}

    // ─── Assign Main Wallets ──────────────────────────────────

    public function assignMainWallets(Merchant $merchant, string $reason = 'registration'): void
    {
        DB::transaction(function () use ($merchant, $reason) {
            foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
                $this->assignMainWalletForChain($merchant, $chain, $reason);
            }
        });
    }

    private function assignMainWalletForChain(
        Merchant $merchant,
        string   $chain,
        string   $reason
    ): void {
        $existing = MerchantMainWalletAssignment::where('merchant_id', $merchant->id)
            ->where('chain', $chain)
            ->where('is_active', true)
            ->first();

        if ($existing) return;

        $mainWallet = MainWallet::getLeastLoaded($chain);

        MerchantMainWalletAssignment::create([
            'merchant_id'     => $merchant->id,
            'chain'           => $chain,
            'main_wallet_id'  => $mainWallet->id,
            'assigned_at'     => now(),
            'assigned_reason' => $reason,
            'is_active'       => true,
        ]);

        $mainWallet->increment('assigned_merchant_count');
    }

    // ─── Generate HD Deposit Address ──────────────────────────

    /**
     * Feature 3: Updated to handle native coin subscriptions.
     * When currency is BNB/TRX/ETH: subscribe to ADDRESS_TRANSACTION.
     * When currency is USDT: subscribe to ADDRESS_EVENT.
     * When both: subscribe to both types.
     */
    public function generateDepositAddress(
        int    $merchantId,
        string $chain,
        int    $paymentOrderId,
        string $currency = 'USDT'
    ): HdDepositAddress {

        // Phase 1: Reserve HD index + create placeholder
        $hdAddress = DB::transaction(function () use (
            $merchantId, $chain, $paymentOrderId, $currency
        ) {
            $masterKey  = HdWalletMasterKey::getActiveForChain($chain);
            $hdIndex    = $masterKey->getAndIncrementIndex();
            $mainWallet = MainWallet::getLeastLoaded($chain);

            return HdDepositAddress::create([
                'payment_order_id'      => $paymentOrderId,
                'merchant_id'           => $merchantId,
                'main_wallet_id'        => $mainWallet->id,
                'chain'                 => $chain,
                'address'               => null,
                'hd_index'              => $hdIndex,
                'master_key_id'         => $masterKey->id,
                'tatum_subscription_id' => null,
                'status'                => 'pending',
            ]);
        });

        // Phase 2: External calls outside DB transaction
        try {
            $masterKey = HdWalletMasterKey::findOrFail($hdAddress->master_key_id);
            $address   = $this->tatum->deriveAddress($chain, $masterKey->xpub, $hdAddress->hd_index);

            $webhookUrl  = route('webhooks.tatum');
            $isNative    = TatumService::isNativeCoin($currency);

            if ($isNative) {
                // Native coin: subscribe to ADDRESS_TRANSACTION only
                $subscriptionId = $this->tatum->subscribeToAddressForNative(
                    $chain, $address, $webhookUrl
                );
                $nativeSubId    = $subscriptionId;
                $tokenSubId     = null;
            } else {
                // USDT: subscribe to ADDRESS_EVENT only
                $subscriptionId = $this->tatum->subscribeToAddress(
                    $chain, $address, $webhookUrl
                );
                $tokenSubId     = $subscriptionId;
                $nativeSubId    = null;
            }

            // Phase 3: Update HD address record
            DB::transaction(function () use (
                $hdAddress, $address, $subscriptionId,
                $tokenSubId, $nativeSubId
            ) {
                $hdAddress->update([
                    'address'               => $address,
                    'tatum_subscription_id' => $subscriptionId,
                    'status'                => 'active',
                ]);

                if ($hdAddress->main_wallet_id) {
                    MainWallet::where('id', $hdAddress->main_wallet_id)
                        ->increment('pending_sweep_in_count');
                }
            });

            Log::info("HD deposit address generated", [
                'chain'           => $chain,
                'currency'        => $currency,
                'address'         => $address,
                'hd_index'        => $hdAddress->hd_index,
                'subscription_id' => $subscriptionId,
                'payment_order'   => $paymentOrderId,
            ]);

            return $hdAddress->fresh();

        } catch (\Exception $e) {
            try {
                $hdAddress->delete();
            } catch (\Exception $inner) {
                Log::warning("Failed to cleanup placeholder HD address: " . $inner->getMessage());
            }
            throw $e;
        }
    }

    // ─── Gas Fee Calculation (USDT only) ─────────────────────
    
    public function calculateGasFee(string $chain): string
    {
        $tracker    = GasFeeTracker::getForChain($chain);
        $multiplier = SystemSetting::get('gas_fee_multiplier', 5);
        $singleHop  = MoneyService::formatToDecimals($tracker->single_hop_cost_usdt, 6);
        return MoneyService::formatToDecimals(
            MoneyService::mul($singleHop, $multiplier, 8),
            6
        );
    }

    /**
     * Allocate an HD deposit address for a ConversionDepositIntent.
     * Re-uses the same safe two-phase reservation + derive + subscribe flow
     * used by generateDepositAddress but attaches the address to the intent.
     */
    public function allocateHdAddressForConversion(\App\Models\ConversionDepositIntent $intent): HdDepositAddress
    {
        // Phase 1: reserve placeholder and hd index atomically
        $hdAddress = DB::transaction(function () use ($intent) {
            $masterKey  = HdWalletMasterKey::getActiveForChain($intent->chain);
            $hdIndex    = $masterKey->getAndIncrementIndex();
            $mainWallet = MainWallet::getLeastLoaded($intent->chain);

            return HdDepositAddress::create([
                'conversion_id'         => $intent->conversion_id ?? null,
                'merchant_id'           => $intent->merchant_id,
                'main_wallet_id'        => $mainWallet->id,
                'chain'                 => $intent->chain,
                'address'               => null,
                'hd_index'              => $hdIndex,
                'master_key_id'         => $masterKey->id,
                'tatum_subscription_id' => null,
                'status'                => 'pending',
            ]);
        });

        // Phase 2: external calls
        try {
            $masterKey = HdWalletMasterKey::findOrFail($hdAddress->master_key_id);
            $address   = $this->tatum->deriveAddress($intent->chain, $masterKey->xpub, $hdAddress->hd_index);
            $webhookUrl = route('webhooks.tatum');

            // Subscription type depends on whether native coin or token
            $isNative = TatumService::isNativeCoin($intent->asset ?? 'USDT');
            if ($isNative) {
                $subscriptionId = $this->tatum->subscribeToAddressForNative(
                    $intent->chain, $address, $webhookUrl
                );
            } else {
                $subscriptionId = $this->tatum->subscribeToAddress(
                    $intent->chain, $address, $webhookUrl
                );
            }

            // Phase 3: persist and attach to ConversionDepositIntent
            DB::transaction(function () use ($hdAddress, $address, $subscriptionId, $intent) {
                $hdAddress->update([
                    'address'               => $address,
                    'tatum_subscription_id' => $subscriptionId,
                    'status'                => 'active',
                ]);

                if ($hdAddress->main_wallet_id) {
                    MainWallet::where('id', $hdAddress->main_wallet_id)
                        ->increment('pending_sweep_in_count');
                }

                $intent->update([
                    'deposit_address' => $address,
                    'hd_address_id'   => $hdAddress->id,
                    'status'          => 'awaiting_payment',
                ]);
            });

            return $hdAddress->fresh();
        } catch (\Exception $e) {
            try { $hdAddress->delete(); } catch (\Exception $inner) { Log::warning($inner->getMessage()); }
            throw $e;
        }
    }

    public function getSweepGasNative(string $chain): string
    {
        $tracker   = GasFeeTracker::getForChain($chain);
        $bufferPct = 1 + (SystemSetting::get('gas_single_hop_buffer_pct', 20) / 100);
        $native    = MoneyService::formatToDecimals($tracker->single_hop_cost_native, 8);
        return MoneyService::formatToDecimals(
            MoneyService::mul($native, $bufferPct, 10),
            8
        );
    }

    /**
     * Feature 3: Get gas reserve for native coin sweep.
     * For native coins we don't send gas — we just keep a small reserve
     * on the HD address for the sweep transaction itself.
     */
    public function getNativeCoinSweepReserve(string $chain): string
    {
        $currency = $this->tatum->getNativeToken($chain);
        $settingKey = 'native_sweep_gas_reserve_' . strtolower($currency);
        $reserve    = SystemSetting::get($settingKey, '0.001');
        $decimals   = $this->tatum->getNativeDecimals($chain);
        return MoneyService::formatToDecimals((string) $reserve, $decimals);
    }

    // ─── Required Confirmations ───────────────────────────────

    /**
     * Feature 3: Extended to handle native coins.
     * BNB uses same confirmations as BEP20.
     * TRX uses same as TRC20.
     * ETH uses same as ERC20.
     */
    public function getRequiredConfirmations(string $chain, string $currency = 'USDT'): int
    {
        $currency = strtoupper($currency);

        // Native coins — use their own settings if configured
        if ($currency === 'BNB') {
            return SystemSetting::get('required_confirmations_bnb', 15);
        }
        if ($currency === 'TRX') {
            return SystemSetting::get('required_confirmations_trx', 20);
        }
        if ($currency === 'ETH') {
            return SystemSetting::get('required_confirmations_eth', 12);
        }

        // USDT — use chain-based settings
        return match ($chain) {
            'TRC20' => SystemSetting::get('required_confirmations_trc20', 20),
            'BEP20' => SystemSetting::get('required_confirmations_bep20', 15),
            'ERC20' => SystemSetting::get('required_confirmations_erc20', 12),
            default => 12,
        };
    }

    // ─── Confirmations Count ──────────────────────────────────

    public function getConfirmations(string $chain, string $txHash, int $txBlock): int
    {
        try {
            $currentBlock = $this->tatum->getCurrentBlock($chain);
            return max(0, $currentBlock - $txBlock);
        } catch (\Exception $e) {
            Log::warning("getConfirmations failed for {$txHash}: " . $e->getMessage());
            return 0;
        }
    }

    // ─── Sweep Threshold Check ────────────────────────────────

    /**
     * Feature 3: Check sweep threshold for any currency.
     */
    public function isBelowSweepThreshold(string $chain, string $currency, string $balance): bool
    {
        $currency = strtoupper($currency);

        if ($currency === 'USDT') {
            $threshold = (string) SystemSetting::get('sweep_threshold_usdt', 5);
            return MoneyService::compare($balance, $threshold, 6) < 0;
        }

        // Native coins
        $tokenSymbol = strtolower($currency); // bnb, trx, eth
        $settingKey  = "sweep_threshold_{$tokenSymbol}";
        $threshold   = (string) SystemSetting::get($settingKey, '0.01');
        $decimals    = $this->tatum->getNativeDecimals($chain);

        return MoneyService::compare($balance, $threshold, $decimals) < 0;
    }

    // ─── Seed EVM Nonce ───────────────────────────────────────

    public function seedNonce(string $chain, string $address): int
    {
        if (!in_array($chain, ['BEP20', 'ERC20'])) {
            return 0;
        }

        $confirmedNonce = $this->tatum->getEvmNonce($chain, $address);

        NonceTracker::updateOrCreate(
            ['wallet_address' => $address, 'chain' => $chain],
            [
                'current_nonce'        => $confirmedNonce,
                'last_confirmed_nonce' => $confirmedNonce,
            ]
        );

        return $confirmedNonce;
    }

    // ─── Cancel Deposit Subscription ─────────────────────────

    public function cancelDepositSubscription(HdDepositAddress $hdAddress): void
    {
        if ($hdAddress->tatum_subscription_id) {
            $this->tatum->cancelSubscription($hdAddress->tatum_subscription_id);
            $hdAddress->update(['tatum_subscription_id' => null]);
        }
    }
}