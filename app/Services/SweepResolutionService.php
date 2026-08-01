<?php

namespace App\Services;

use App\Models\BlockchainTransaction;
use App\Models\PaymentOrder;
use App\Support\LogSanitizer;
use Illuminate\Support\Facades\Log;

class SweepResolutionService
{
    public function __construct(
        private TatumService $tatum,
        private WalletService $walletService,
    ) {}

    public function resolveTxId(string $chain, string $txRef, string $txType = ''): string
    {
        if ($this->looksLikeTxId($chain, $txRef)) {
            BlockchainTransaction::where('kms_tx_ref', $txRef)
                ->orWhere('tx_hash', $txRef)
                ->update([
                    'tx_hash' => $txRef,
                    'status' => 'confirming',
                ]);
            return $txRef;
        }

        Log::info('Resolving KMS reference to txId', LogSanitizer::sanitize([
            'kms_ref' => $txRef,
            'type' => $txType,
        ]));

        $txId = $this->tatum->waitForKmsCompletion(
            kmsId: $txRef,
            timeout: 180,
            interval: 10,
        );

        BlockchainTransaction::where('kms_tx_ref', $txRef)
            ->update([
                'tx_hash' => $txId,
                'status' => 'confirming',
            ]);

        PaymentOrder::where('sweep_gas_tx_hash', $txRef)
            ->update(['sweep_gas_tx_hash' => $txId]);

        PaymentOrder::where('sweep_tx_hash', $txRef)
            ->update(['sweep_tx_hash' => $txId]);

        Log::info('KMS reference resolved', LogSanitizer::sanitize([
            'kms_ref' => $txRef,
            'tx_id' => $txId,
        ]));

        return $txId;
    }

    public function waitForConfirmation(string $chain, string $txHash, int $timeout = 600): void
    {
        $startTime = time();
        $requiredConf = $this->walletService->getRequiredConfirmations($chain);

        while (true) {
            if (time() - $startTime > $timeout) {
                $actuallyConfirmed = $this->verifyOnChain($chain, $txHash);

                if ($actuallyConfirmed) {
                    Log::warning('KMS reported timeout but tx confirmed on-chain', LogSanitizer::sanitize([
                        'tx_hash' => $txHash,
                        'chain' => $chain,
                    ]));

                    BlockchainTransaction::where('tx_hash', $txHash)
                        ->update([
                            'status' => 'confirmed',
                            'confirmed_at' => now(),
                        ]);
                    return;
                }

                throw new \RuntimeException("Timeout ({$timeout}s) waiting for confirmation: {$txHash}");
            }

            $txBlock = $this->tatum->getTransactionBlock($chain, $txHash);

            if ($txBlock && $txBlock > 0) {
                if ($chain === 'TRC20') {
                    try {
                        $tx = $this->tatum->getTronTransaction($txHash);
                        if (!$this->tatum->isTronTxSuccess($tx)) {
                            throw new \RuntimeException("TRON transaction failed on-chain: {$txHash}");
                        }
                    } catch (\RuntimeException $e) {
                        throw $e;
                    } catch (\Exception $e) {
                    }
                }

                $confirmations = $this->walletService->getConfirmations($chain, $txHash, $txBlock);

                BlockchainTransaction::where('tx_hash', $txHash)
                    ->update([
                        'confirmations' => $confirmations,
                        'block_number' => $txBlock,
                        'status' => 'confirming',
                    ]);

                if ($confirmations >= $requiredConf) {
                    BlockchainTransaction::where('tx_hash', $txHash)
                        ->update([
                            'status' => 'confirmed',
                            'confirmed_at' => now(),
                        ]);

                    Log::info('Transaction confirmed', LogSanitizer::sanitize([
                        'tx_hash' => $txHash,
                        'confirmations' => $confirmations,
                        'chain' => $chain,
                    ]));
                    return;
                }
            }

            sleep(15);
        }
    }

    public function verifyOnChain(string $chain, string $txHash): bool
    {
        try {
            $txBlock = $this->tatum->getTransactionBlock($chain, $txHash);

            if (!$txBlock || $txBlock === 0) {
                return false;
            }

            $confirmations = $this->walletService->getConfirmations($chain, $txHash, $txBlock);
            $required = $this->walletService->getRequiredConfirmations($chain);

            if ($chain === 'TRC20') {
                $tx = $this->tatum->getTronTransaction($txHash);
                return $this->tatum->isTronTxSuccess($tx)
                    && $confirmations >= $required;
            }

            return $confirmations >= $required;
        } catch (\Exception $e) {
            Log::warning('verifyOnChain failed', LogSanitizer::sanitize([
                'tx_hash' => $txHash,
                'error' => $e->getMessage(),
            ]));
            return false;
        }
    }

    public function looksLikeTxId(string $chain, string $ref): bool
    {
        return match ($chain) {
            'TRC20' => strlen($ref) === 64 && ctype_xdigit($ref),
            'BEP20', 'ERC20' => str_starts_with($ref, '0x') && strlen($ref) === 66,
            default => false,
        };
    }
}
