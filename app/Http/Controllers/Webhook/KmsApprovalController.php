<?php
// app/Http/Controllers/Webhook/KmsApprovalController.php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\BlockchainTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class KmsApprovalController extends Controller
{
    /**
     * KMS Daemon calls: GET /api/kms-approve/{transactionId}
     *
     * BUG FIX: Added transactionId format validation before DB query.
     * BUG FIX: Added rate limiting (in route).
     * BUG FIX: More specific status check.
     */
    public function approve(Request $request, string $transactionId): Response
    {
        // Validate format before any DB query (security + performance)
        if (!$this->isValidTransactionId($transactionId)) {
            Log::warning("KMS approval rejected: invalid tx ID format", \App\Support\LogSanitizer::sanitize([
                'tx_id' => substr($transactionId, 0, 20) . '...',
                'ip'    => $request->ip(),
            ]));
            return response('Invalid transaction ID format', 400);
        }

        // IP whitelist check
        if (!$this->isKmsServerIp($request->ip())) {
            Log::warning("KMS approval rejected: unauthorized IP", \App\Support\LogSanitizer::sanitize([
                'ip' => $request->ip(),
            ]));
            return response('Forbidden', 403);
        }

        // Check our records
        $knownTx = BlockchainTransaction::where('kms_tx_ref', $transactionId)
            ->whereIn('status', ['broadcasting', 'confirming'])
            ->first();

        if (!$knownTx) {
            // Check if it's a tx we already finalized (idempotency)
            $finalizedTx = BlockchainTransaction::where('kms_tx_ref', $transactionId)
                ->whereIn('status', ['confirmed', 'failed'])
                ->first();

            if ($finalizedTx) {
                Log::info("KMS approval: tx already finalized", \App\Support\LogSanitizer::sanitize([
                    'tx_id'  => $transactionId,
                    'status' => $finalizedTx->status,
                ]));
                // Still return 200 for finalized — KMS may retry
                return response('OK', 200);
            }

            Log::warning("KMS approval rejected: unknown transaction", \App\Support\LogSanitizer::sanitize([
                'tx_id' => $transactionId,
            ]));
            return response('Unknown transaction', 403);
        }

        Log::info("KMS approval granted", [
            'tx_id'      => $transactionId,
            'type'       => $knownTx->tx_type,
            'chain'      => $knownTx->chain,
            'amount'     => $knownTx->amount,
            'to_address' => $knownTx->to_address,
        ]);

        // 200 = KMS proceeds to sign and broadcast
        return response('OK', 200);
    }

    // ─── Validate Transaction ID Format ───────────────────────

    private function isValidTransactionId(string $id): bool
    {
        // UUID format (Tatum internal pending IDs)
        if (preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $id
        )) {
            return true;
        }

        // 64-char hex (TRON txId)
        if (preg_match('/^[0-9a-fA-F]{64}$/', $id)) {
            return true;
        }

        // 0x + 64-char hex (EVM txId)
        if (preg_match('/^0x[0-9a-fA-F]{64}$/', $id)) {
            return true;
        }

        return false;
    }

    // ─── KMS Server IP Whitelist ──────────────────────────────

    private function isKmsServerIp(string $ip): bool
    {
        $allowedIps = array_filter(
            explode(',', config('services.tatum.kms_server_ips', ''))
        );

        // Dev mode: allow all if no IPs configured
        if (empty($allowedIps)) {
            if (!app()->isProduction()) {
                return true;
            }
            Log::critical('TATUM_KMS_SERVER_IPS not configured in production!');
            return false;
        }

        return in_array(trim($ip), array_map('trim', $allowedIps));
    }
}