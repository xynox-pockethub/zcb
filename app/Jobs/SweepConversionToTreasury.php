<?php
// app/Jobs/SweepConversionToTreasury.php

namespace App\Jobs;

use App\Models\BlockchainTransaction;
use App\Models\ConversionDepositIntent;
use App\Models\HdDepositAddress;
use App\Services\ConversionTreasurySweepService;
use App\Services\TatumService;
use App\Services\WalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SweepConversionToTreasury implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 300;

    public function __construct(public readonly int $intentId) {}

    public function handle(TatumService $tatum, ConversionTreasurySweepService $resolver, WalletService $walletService): void
    {
        $intent = ConversionDepositIntent::find($this->intentId);
        if (!$intent) {
            Log::warning('SweepConversionToTreasury: intent not found', ['intent_id' => $this->intentId]);
            return;
        }

        if ($intent->status !== 'sweeping_to_treasury') {
            Log::info('SweepConversionToTreasury: intent not in sweeping state, skipping', ['intent_id' => $intent->id, 'status' => $intent->status]);
            return;
        }

        $hdAddress = HdDepositAddress::find($intent->hd_address_id);
        if (!$hdAddress) {
            $intent->update(['status' => 'manual_review', 'failure_reason' => 'Missing hd_address for sweep']);
            Log::error('SweepConversionToTreasury: hd address missing', ['intent_id' => $intent->id]);
            return;
        }

        try {
            $treasury = $resolver->resolveDestination($intent);
        } catch (\Throwable $e) {
            Log::error('SweepConversionToTreasury: failed to resolve treasury', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
            $intent->update(['status' => 'manual_review', 'failure_reason' => 'Unable to resolve treasury']);
            return;
        }

        $amount = $intent->received_amount;
        $chain  = $intent->chain;
        $token  = $intent->asset;

        // Create placeholder BlockchainTransaction (kms ref will be updated)
        $btx = BlockchainTransaction::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'conversion_id' => $intent->conversion_id ?? null,
            'merchant_id' => $intent->merchant_id ?? null,
            'tx_type' => 'sweep_hd_to_treasury',
            'chain' => $chain,
            'token' => $token,
            'from_address' => $hdAddress->address,
            'to_address' => $treasury->address,
            'amount' => $amount,
            'status' => 'broadcasting',
        ]);

        try {
            if (strtoupper($token) === 'USDT') {
                // EVM/TRON token send from HD
                $signatureId = $hdAddress->masterKey->tatum_signature_id;
                $hdIndex     = $hdAddress->hd_index;

                // Estimate fee for EVM token transfers where applicable
                $fee = [];
                if (in_array($chain, ['ERC20', 'BEP20'], true)) {
                    $fee = $tatum->estimateEvmTokenFee($chain, $hdAddress->address, $treasury->address, $amount);
                }

                $kmsRef = $tatum->sendUsdt($chain, $treasury->address, $amount, $signatureId, null, $hdIndex, $fee);

            } else {
                // Native coin sweep from HD
                $signatureId = $hdAddress->masterKey->tatum_signature_id;
                $hdIndex     = $hdAddress->hd_index;
                $fee = [];

                // For EVM native
                if (in_array($chain, ['ERC20', 'BEP20'], true)) {
                    $fee = $tatum->estimateEvmNativeFee($chain, $hdAddress->address, $treasury->address);
                    $kmsRef = $tatum->sendEvmNativeFromHd($chain, $treasury->address, $amount, $signatureId, $hdIndex, null, $fee);
                } elseif ($chain === 'TRC20') {
                    $kmsRef = $tatum->sendTrxFromHd($treasury->address, $amount, $signatureId, $hdIndex);
                } else {
                    throw new \RuntimeException('Unsupported chain for sweep: ' . $chain);
                }
            }

            // Persist kms ref on blockchain transaction
            $btx->update(['kms_tx_ref' => $kmsRef]);

            // Dispatch poller job to resolve KMS -> txHash and confirm
            PollConversionKmsAndConfirm::dispatch($kmsRef, $intent->id, $chain, $hdAddress->id, $treasury->id)->onQueue('sweeps');

            Log::info('SweepConversionToTreasury: dispatched KMS poller', ['intent_id' => $intent->id, 'kms_ref' => $kmsRef]);

        } catch (\Throwable $e) {
            Log::error('SweepConversionToTreasury: failed to create/send sweep tx', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
            $btx->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
            $intent->update(['status' => 'manual_review', 'failure_reason' => 'Sweep broadcast failed']);
            return;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('SweepConversionToTreasury job failed permanently', ['intent_id' => $this->intentId, 'error' => $exception->getMessage()]);
    }
}
