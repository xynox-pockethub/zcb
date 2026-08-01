<?php
// app/Services/TreasuryService.php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\NonceTracker;
use App\Models\TreasuryLedger;
use App\Models\TreasuryWallet;
use App\Support\LogSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TreasuryService
{
    public function __construct(
        private TatumService        $tatum,
        private WalletService       $walletService,
        private NotificationService $notification
    ) {}

    // ─── Withdraw USDT from Treasury to External Wallet ───────

    /**
     * Admin-initiated on-chain withdrawal from treasury.
     * Requires admin 2FA (enforced in controller).
     * Sends USDT via KMS — treasury wallet is private_key type (no hdIndex).
     * Records in treasury_ledger + blockchain_transactions.
     * Alerts all admin emails.
     *
     * @throws \InvalidArgumentException  address format invalid / insufficient balance
     * @throws \RuntimeException          Tatum API failure
     */
    public function withdrawToExternal(
        string $chain,
        string $toAddress,
        string $amount,
        string $description,
        int    $adminId
    ): array {
        // 1. Validate address format
        $this->validateAddress($chain, $toAddress);

        // 2. Get and lock treasury wallet
        $treasury = TreasuryWallet::where('chain', $chain)
            ->where('is_active', true)
            ->firstOrFail();

        // 3. BCMath balance check
        $available = MoneyService::formatToDecimals($treasury->cached_usdt_balance, 6);
        $amountStr = MoneyService::formatToDecimals($amount, 6);

        if (MoneyService::compare($available, $amountStr, 6) < 0) {
            throw new \InvalidArgumentException(
                "Insufficient treasury balance. " .
                "Available: {$available} USDT, Requested: {$amountStr} USDT"
            );
        }

        // 4. Get nonce for EVM chains
        $nonce = null;
        if (in_array($chain, ['BEP20', 'ERC20'])) {
            $nonce = NonceTracker::getNextNonce($treasury->address, $chain);
        }

        // 5. Estimate fee for EVM
        $fee = [];
        if (in_array($chain, ['BEP20', 'ERC20'])) {
            try {
                $fee = $this->tatum->estimateEvmTokenFee(
                    $chain,
                    $treasury->address,
                    $toAddress,
                    $amountStr
                );
            } catch (\Exception $e) {
                Log::warning('TreasuryService: fee estimation failed, using defaults', [
                    'chain' => $chain,
                    'error' => $e->getMessage(),
                ]);
                $fee = ['gas_limit' => 65000, 'gas_price' => $chain === 'BEP20' ? 5 : 20];
            }
        }

        // 6. Send USDT via KMS
        // Treasury is private_key type — NO hdIndex
        $txRef = $this->tatum->sendUsdt(
            chain:       $chain,
            toAddress:   $toAddress,
            amount:      $amountStr,
            signatureId: $treasury->tatum_signature_id,
            nonce:       $nonce,
            hdIndex:     null,
            fee:         $fee,
            feeLimit:    100
        );

        Log::info('TreasuryService: withdrawal initiated', LogSanitizer::sanitize([
            'chain'      => $chain,
            'amount'     => $amountStr,
            'to_address' => $toAddress,
            'tx_ref'     => $txRef,
            'admin_id'   => $adminId,
        ]));

        // 7. Record in DB atomically
        DB::transaction(function () use (
            $treasury, $chain, $toAddress,
            $amountStr, $txRef, $description, $adminId
        ) {
            $balanceBefore = MoneyService::formatToDecimals($treasury->cached_usdt_balance, 6);
            $balanceAfter  = MoneyService::sub($balanceBefore, $amountStr, 6);

            // Deduct from treasury cached balance
            DB::statement(
                'UPDATE treasury_wallets
                 SET cached_usdt_balance = cached_usdt_balance - ?,
                     balance_updated_at  = ?
                 WHERE id = ?',
                [$amountStr, now(), $treasury->id]
            );

            // Treasury ledger entry
            TreasuryLedger::create([
                'treasury_wallet_id' => $treasury->id,
                'chain'              => $chain,
                'entry_type'         => 'debit_external_withdrawal',
                'amount'             => $amountStr,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'reference_type'     => 'admin',
                'tx_hash'            => $txRef,
                'description'        => $description,
                'created_by'         => 'admin:' . $adminId,
            ]);

            // Blockchain transaction record
            BlockchainTransaction::create([
                'uuid'                   => Str::uuid(),
                'tx_type'                => 'treasury_external_withdrawal',
                'chain'                  => $chain,
                'token'                  => 'USDT',
                'from_address'           => $treasury->address,
                'to_address'             => $toAddress,
                'amount'                 => $amountStr,
                'kms_tx_ref'             => $txRef,
                'tx_hash'                => null,
                'required_confirmations' => $this->walletService->getRequiredConfirmations($chain),
                'status'                 => 'broadcasting',
            ]);
        });

        // 8. Alert all admins
        $this->notification->alertAdmin(
            "Treasury Withdrawal Initiated — {$chain}",
            "Admin #{$adminId} initiated a treasury withdrawal:\n\n" .
            "Chain:       {$chain}\n" .
            "Amount:      {$amountStr} USDT\n" .
            "To Address:  {$toAddress}\n" .
            "Description: {$description}\n" .
            "TX Ref:      {$txRef}\n\n" .
            "Please monitor the transaction on-chain."
        );

        return [
            'tx_ref'     => $txRef,
            'chain'      => $chain,
            'amount'     => $amountStr,
            'to_address' => $toAddress,
            'status'     => 'broadcasting',
        ];
    }

    // ─── Get Treasury Balance Summary ─────────────────────────

    /**
     * Get all treasury wallets with live on-chain balance comparison.
     * Used in admin treasury overview.
     */
    public function getTreasurySummary(): array
    {
        $wallets = TreasuryWallet::where('is_active', true)->get();
        $summary = [];

        foreach ($wallets as $wallet) {
            try {
                $onChain = $this->tatum->getUsdtBalance($wallet->chain, $wallet->address);
                $cached  = MoneyService::formatToDecimals($wallet->cached_usdt_balance, 6);
                $diff    = MoneyService::sub($onChain, $cached, 6);

                $summary[] = [
                    'chain'             => $wallet->chain,
                    'address'           => $wallet->address,
                    'cached_balance'    => $cached,
                    'on_chain_balance'  => $onChain,
                    'difference'        => $diff,
                    'is_synced'         => bccomp(ltrim($diff, '-'), '0.001000', 6) <= 0,
                    'is_low'            => $wallet->isBalanceLow(),
                    'low_alert_usdt'    => MoneyService::formatToDecimals($wallet->low_balance_alert_usdt, 6),
                    'balance_updated_at'=> $wallet->balance_updated_at,
                ];
            } catch (\Exception $e) {
                Log::warning("TreasuryService: balance fetch failed for {$wallet->chain}", [
                    'error' => $e->getMessage(),
                ]);
                $summary[] = [
                    'chain'          => $wallet->chain,
                    'address'        => $wallet->address,
                    'cached_balance' => MoneyService::formatToDecimals($wallet->cached_usdt_balance, 6),
                    'on_chain_balance' => null,
                    'error'          => 'Balance fetch failed',
                ];
            }
        }

        return $summary;
    }

    // ─── Get Treasury Withdrawal History ──────────────────────

    /**
     * List all treasury → external withdrawals.
     */
    public function getWithdrawalHistory(
        ?string $chain    = null,
        int     $perPage  = 20
    ) {
        $query = TreasuryLedger::with('treasuryWallet')
            ->where('entry_type', 'debit_external_withdrawal')
            ->orderByDesc('created_at');

        if ($chain) {
            $query->where('chain', $chain);
        }

        return $query->paginate($perPage);
    }

    // ─── Address Format Validation ────────────────────────────

    private function validateAddress(string $chain, string $address): void
    {
        $valid = match ($chain) {
            'TRC20' => (bool) preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address),
            'BEP20',
            'ERC20' => (bool) preg_match('/^0x[a-fA-F0-9]{40}$/', $address),
            default => false,
        };

        if (!$valid) {
            throw new \InvalidArgumentException(
                "Invalid {$chain} wallet address format: {$address}"
            );
        }
    }
}