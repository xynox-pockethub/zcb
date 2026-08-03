<?php
// app/Services/TatumService.php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TatumService
{
    private string $baseUrl;
    private string $apiKey;

    // ── Chain name maps ───────────────────────────────────────

    private array $v3Chain = [
        'BEP20' => 'bsc',
        'TRC20' => 'tron',
        'ERC20' => 'ethereum',
    ];

    private array $v4Chain = [
        'BEP20' => 'bsc-mainnet',
        'TRC20' => 'tron-mainnet',
        'ERC20' => 'ethereum-mainnet',
    ];

    private array $subChain = [
        'BEP20' => 'BSC',
        'TRC20' => 'TRON',
        'ERC20' => 'ETH',
    ];

    // USDT contract addresses
    private array $usdtContracts = [
        'BEP20' => '0x55d398326f99059fF775485246999027B3197955',
        'TRC20' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
        'ERC20' => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
    ];

    // USDT decimals per chain
    private array $usdtDecimals = [
        'BEP20' => 18,
        'TRC20' => 6,
        'ERC20' => 6,
    ];

    // ── Feature 3: Native coin metadata ──────────────────────

    // Native token symbol per chain
    private array $nativeToken = [
        'BEP20' => 'BNB',
        'TRC20' => 'TRX',
        'ERC20' => 'ETH',
    ];

    // Native token decimals per chain
    private array $nativeDecimals = [
        'BEP20' => 18,  // BNB uses 18 decimals (wei)
        'TRC20' => 6,   // TRX uses 6 decimals (sun)
        'ERC20' => 18,  // ETH uses 18 decimals (wei)
    ];

    // Currency → chain mapping (for native coins)
    private array $currencyChain = [
        'BNB' => 'BEP20',
        'TRX' => 'TRC20',
        'ETH' => 'ERC20',
    ];

    public function __construct()
    {
        $this->baseUrl = config('services.tatum.base_url', 'https://api.tatum.io');
        $this->apiKey  = config('services.tatum.api_key') ?? '';
    }

    // ═══════════════════════════════════════════════════════════
    // HD WALLET — Address Derivation
    // ═══════════════════════════════════════════════════════════

    public function deriveAddress(string $chain, string $xpub, int $index): string
    {
        $c        = $this->v3Chain[$chain];
        $response = $this->get("/v3/{$c}/address/{$xpub}/{$index}");
        return $response['address'];
    }

    // ═══════════════════════════════════════════════════════════
    // SUBSCRIPTIONS
    // ═══════════════════════════════════════════════════════════

    /**
     * Subscribe to USDT (token) events on an address.
     * Uses ADDRESS_EVENT type — fires on token transfers.
     * Used for USDT payment monitoring.
     */
    public function subscribeToAddress(
        string $chain,
        string $address,
        string $webhookUrl
    ): string {
        $response = $this->post('/v4/subscription', [
            'type' => 'ADDRESS_EVENT',
            'attr' => [
                'address' => $address,
                'chain'   => $this->subChain[$chain],
                'url'     => $webhookUrl,
            ],
            'finality' => config('services.tatum.gateway_finality', 'confirmed'),
            'templateId' => config('services.tatum.webhook_template', 'enriched'),
        ]);

        return $response['id'];
    }

    /**
     * Feature 3: Subscribe to NATIVE COIN events on an address.
     * Uses ADDRESS_TRANSACTION type — fires on native transfers (BNB/TRX/ETH).
     *
     * Note: One address needs TWO subscriptions if accepting both
     *       USDT and native coin — one ADDRESS_EVENT + one ADDRESS_TRANSACTION.
     *       However, ADDRESS_TRANSACTION also fires for token events on some chains.
     *       Safest: subscribe to both types when native coin is enabled.
     */
    public function subscribeToAddressForNative(
        string $chain,
        string $address,
        string $webhookUrl
    ): string {
        $response = $this->post('/v4/subscription', [
            // ADDRESS_EVENT is documented and stable across the current v4 alert
            // schema. Do not enable INCOMING_NATIVE_TX until its provider-account
            // schema is confirmed in sandbox.
            'type' => 'ADDRESS_EVENT',
            'attr' => [
                'address' => $address,
                'chain'   => $this->subChain[$chain],
                'url'     => $webhookUrl,
            ],
            'finality' => config('services.tatum.gateway_finality', 'confirmed'),
            'templateId' => config('services.tatum.webhook_template', 'enriched'),
        ]);

        return $response['id'];
    }

    /**
     * Feature 3: Subscribe to ALL events (native + token) on an address.
     * Returns array with both subscription IDs.
     * Use when address accepts BOTH USDT and native coin.
     */
    public function subscribeToAddressForAll(
        string $chain,
        string $address,
        string $webhookUrl
    ): array {
        $tokenSubId  = $this->subscribeToAddress($chain, $address, $webhookUrl);
        $nativeSubId = $this->subscribeToAddressForNative($chain, $address, $webhookUrl);

        return [
            'token_subscription_id'  => $tokenSubId,
            'native_subscription_id' => $nativeSubId,
        ];
    }

    public function setWebhookHmacSecret(string $secret): void
    {
        $this->put('/v4/subscription', ['hmacSecret' => $secret]);
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        try {
            $this->delete("/v4/subscription/{$subscriptionId}");
        } catch (\Exception $e) {
            Log::warning("Failed to cancel Tatum subscription: {$subscriptionId}", [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function listSubscriptions(): array
    {
        return $this->get('/v4/subscription');
    }

    // ═══════════════════════════════════════════════════════════
    // BALANCES
    // ═══════════════════════════════════════════════════════════

    /**
     * Feature 3: Unified balance getter.
     * Routes to correct method based on currency.
     * currency: USDT, BNB, TRX, ETH
     */
    public function getBalance(string $chain, string $address, string $currency): string
    {
        $currency = strtoupper($currency);

        return match ($currency) {
            'USDT'  => $this->getUsdtBalance($chain, $address),
            'BNB',
            'TRX',
            'ETH'   => $this->getNativeBalance($chain, $address),
            default => throw new \InvalidArgumentException("Unknown currency: {$currency}"),
        };
    }

    public function getUsdtBalance(string $chain, string $address): string
    {
        if ($chain === 'TRC20') {
            return $this->getTrc20UsdtBalance($address);
        }
        return $this->getEvmUsdtBalance($chain, $address);
    }

    public function getNativeBalance(string $chain, string $address): string
    {
        return match ($chain) {
            'TRC20' => $this->getTrxBalance($address),
            'BEP20' => $this->getBnbBalance($address),
            'ERC20' => $this->getEthBalance($address),
            default => MoneyService::formatToDecimals('0', 6),
        };
    }

    private function getEvmUsdtBalance(string $chain, string $address): string
    {
        try {
            $response = $this->get('/v4/data/wallet/portfolio', [
                'chain'      => $this->v4Chain[$chain],
                'addresses'  => $address,
                'tokenTypes' => 'fungible',
            ]);

            $contract = strtolower($this->usdtContracts[$chain]);
            $items    = $response['result'] ?? $response;

            foreach ($items as $item) {
                $tokenAddr = strtolower($item['tokenAddress'] ?? '');
                if ($tokenAddr === $contract) {
                    $decimals = $this->usdtDecimals[$chain] ?? 6;
                    return MoneyService::formatToDecimals($item['balance'] ?? '0', $decimals);
                }
            }
            return MoneyService::formatToDecimals('0', 6);

        } catch (\Exception $e) {
            Log::warning("getEvmUsdtBalance failed for {$chain}/{$address}", \App\Support\LogSanitizer::sanitize([
                'error' => $e->getMessage(),
            ]));
            return MoneyService::formatToDecimals('0', 6);
        }
    }

    private function getTrc20UsdtBalance(string $address): string
    {
        try {
            $response = $this->get("/v3/tron/account/{$address}");
            $tokens   = $response['trc20'] ?? [];
            $contract = $this->usdtContracts['TRC20'];

            foreach ($tokens as $token) {
                if (isset($token[$contract])) {
                    return MoneyService::div((string) $token[$contract], '1000000', 6);
                }
            }
            return MoneyService::formatToDecimals('0', 6);

        } catch (\Exception $e) {
            Log::info("getTrc20UsdtBalance: address likely unfunded", \App\Support\LogSanitizer::sanitize([
                'address' => $address,
                'error'   => $e->getMessage(),
            ]));
            return MoneyService::formatToDecimals('0', 6);
        }
    }

    private function getTrxBalance(string $address): string
    {
        try {
            $response = $this->get("/v3/tron/account/{$address}");
            // balance is in SUN (1 TRX = 1,000,000 SUN)
            return MoneyService::div((string) ($response['balance'] ?? '0'), '1000000', 6);
        } catch (\Exception $e) {
            Log::info("getTrxBalance: address likely unfunded", \App\Support\LogSanitizer::sanitize([
                'address' => $address,
                'error'   => $e->getMessage(),
            ]));
            return MoneyService::formatToDecimals('0', 6);
        }
    }

    private function getBnbBalance(string $address): string
    {
        try {
            $response = $this->get("/v3/bsc/account/balance/{$address}");
            // Tatum v3 /v3/bsc/account/balance returns balance in BNB
            // (human readable, e.g. "1.5" = 1.5 BNB)
            // We store as 18-decimal string for BCMath precision
            $raw = (string) ($response['balance'] ?? '0');
            return MoneyService::formatToDecimals($raw, 18);
        } catch (\Exception $e) {
            Log::warning("getBnbBalance failed for {$address}", ['error' => $e->getMessage()]);
            return '0.000000000000000000';
        }
    }

    private function getEthBalance(string $address): string
    {
        try {
            $response = $this->get("/v3/ethereum/account/balance/{$address}");
            // Tatum v3 /v3/ethereum/account/balance returns balance in ETH
            // (human readable, e.g. "0.5" = 0.5 ETH)
            $raw = (string) ($response['balance'] ?? '0');
            return MoneyService::formatToDecimals($raw, 18);
        } catch (\Exception $e) {
            Log::warning("getEthBalance failed for {$address}", ['error' => $e->getMessage()]);
            return '0.000000000000000000';
        }
    }

    // ═══════════════════════════════════════════════════════════
    // NONCE
    // ═══════════════════════════════════════════════════════════

    public function getEvmNonce(string $chain, string $address): int
    {
        $c        = $this->v3Chain[$chain];
        $response = $this->getRaw("/v3/{$c}/transaction/count/{$address}");
        return (int) $response;
    }

    // ═══════════════════════════════════════════════════════════
    // FEE ESTIMATION
    // ═══════════════════════════════════════════════════════════

    public function estimateEvmTokenFee(
        string $chain,
        string $senderAddress,
        string $recipientAddress,
        string $amount
    ): array {
        $response = $this->post('/v3/blockchain/estimate', [
            'chain'           => $this->subChain[$chain],
            'type'            => 'TRANSFER_ERC20',
            'sender'          => $senderAddress,
            'recipient'       => $recipientAddress,
            'contractAddress' => $this->usdtContracts[$chain],
            'amount'          => $amount,
        ]);

        return [
            'gas_limit' => (int) ($response['gasLimit'] ?? 65000),
            'gas_price'  => (string) ($response['gasPrice'] ?? '5'),
        ];
    }

    public function estimateEvmNativeFee(
        string $chain,
        string $senderAddress,
        string $recipientAddress
    ): array {
        $response = $this->post('/v3/blockchain/estimate', [
            'chain'     => $this->subChain[$chain],
            'type'      => 'TRANSFER_NATIVE',
            'sender'    => $senderAddress,
            'recipient' => $recipientAddress,
            'amount'    => '0.001',
        ]);

        return [
            'gas_limit' => (int) ($response['gasLimit'] ?? 21000),
            'gas_price'  => (string) ($response['gasPrice'] ?? '5'),
        ];
    }

    // ═══════════════════════════════════════════════════════════
    // SEND NATIVE TOKEN
    // ═══════════════════════════════════════════════════════════

    public function sendNativeEvm(
        string $chain,
        string $toAddress,
        $amount,
        string $signatureId,
        array  $fee = [],
        ?int   $nonce = null
    ): string {
        $c               = $this->v3Chain[$chain];
        $nativeDecimals  = $this->nativeDecimals[$chain]; // 18 for BNB/ETH
        $formattedAmount = MoneyService::formatToDecimals($amount, $nativeDecimals);

        $payload = [
            'to'          => $toAddress,
            'amount'      => $formattedAmount,
            'currency'    => $this->nativeToken[$chain],
            'signatureId' => $signatureId,
        ];

        if ($nonce !== null) {
            $payload['nonce'] = $nonce;
        }

        if (!empty($fee)) {
            $payload['fee'] = [
                'gasLimit' => (string) ($fee['gas_limit'] ?? '21000'),
                'gasPrice' => (string) ($fee['gas_price'] ?? '5'),
            ];
        }

        $response = $this->post("/v3/{$c}/transaction", $payload);
        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    public function sendNativeTrx(
        string $toAddress,
        $amount,
        string $signatureId
    ): string {
        // TRX uses 6 decimals (sun)
        $formattedAmount = MoneyService::formatToDecimals($amount, 6);

        $response = $this->post('/v3/tron/transaction', [
            'to'          => $toAddress,
            'amount'      => $formattedAmount,
            'signatureId' => $signatureId,
        ]);

        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    public function sendNative(
        string $chain,
        string $toAddress,
        $amount,
        string $signatureId,
        array  $fee = [],
        ?int   $nonce = null
    ): string {
        return match ($chain) {
            'TRC20' => $this->sendNativeTrx($toAddress, $amount, $signatureId),
            'BEP20',
            'ERC20' => $this->sendNativeEvm($chain, $toAddress, $amount, $signatureId, $fee, $nonce),
            default => throw new \InvalidArgumentException("Unsupported chain: {$chain}"),
        };
    }

    // ═══════════════════════════════════════════════════════════
    // SEND NATIVE FROM HD MNEMONIC WALLET
    // ═══════════════════════════════════════════════════════════

    /**
     * Send TRX from HD mnemonic wallet.
     * Requires hdIndex — KMS uses it to derive correct child key.
     * Used for native coin sweeps (TRC20).
     */
    public function sendTrxFromHd(
        string $toAddress,
        string $amount,
        string $signatureId,
        int    $hdIndex
    ): string {
        $response = $this->post('/v3/tron/transaction', [
            'to'          => $toAddress,
            'amount'      => MoneyService::formatToDecimals($amount, 6),
            'signatureId' => $signatureId,
            'index'       => $hdIndex,
        ]);

        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    /**
     * Send BNB or ETH from HD mnemonic wallet.
     * Requires hdIndex — KMS uses it to derive correct child key.
     * Used for native coin sweeps (BEP20/ERC20).
     */
    public function sendEvmNativeFromHd(
        string $chain,
        string $toAddress,
        string $amount,
        string $signatureId,
        int    $hdIndex,
        ?int   $nonce = null,
        array  $fee   = []
    ): string {
        $v3Chain  = $chain === 'BEP20' ? 'bsc' : 'ethereum';
        $currency = $chain === 'BEP20' ? 'BNB' : 'ETH';
        $decimals = 18; // BNB and ETH both 18 decimals

        $payload = [
            'to'          => $toAddress,
            'amount'      => MoneyService::formatToDecimals($amount, $decimals),
            'currency'    => $currency,
            'signatureId' => $signatureId,
            'index'       => $hdIndex,
        ];

        if ($nonce !== null) {
            $payload['nonce'] = $nonce;
        }

        if (!empty($fee)) {
            $payload['fee'] = [
                'gasLimit' => (string) ($fee['gas_limit'] ?? '21000'),
                'gasPrice' => (string) ($fee['gas_price'] ?? '5'),
            ];
        }

        $response = $this->post("/v3/{$v3Chain}/transaction", $payload);
        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    // ═══════════════════════════════════════════════════════════
    // SEND USDT
    // ═══════════════════════════════════════════════════════════

    public function sendEvmUsdt(
        string $chain,
        string $toAddress,
        $amount,
        string $signatureId,
        int    $nonce = null,
        int    $hdIndex = null,
        array  $fee = []
    ): string {
        $decimals = $this->usdtDecimals[$chain];

        $payload = [
            'chain'           => $this->subChain[$chain],
            'contractAddress' => $this->usdtContracts[$chain],
            'digits'          => $decimals,
            'amount'          => $this->formatAmount($amount, $decimals),
            'to'              => $toAddress,
            'signatureId'     => $signatureId,
        ];

        if ($nonce !== null)   { $payload['nonce'] = $nonce; }
        if ($hdIndex !== null) { $payload['index'] = $hdIndex; }

        if (!empty($fee)) {
            $payload['fee'] = [
                'gasLimit' => (string) ($fee['gas_limit'] ?? '65000'),
                'gasPrice' => (string) ($fee['gas_price'] ?? '5'),
            ];
        }

        $response = $this->post('/v3/blockchain/token/transaction', $payload);
        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    public function sendTrc20Usdt(
        string $toAddress,
        $amount,
        string $signatureId,
        int    $hdIndex = null,
        int    $feeLimit = 100
    ): string {
        $payload = [
            'to'           => $toAddress,
            'tokenAddress' => $this->usdtContracts['TRC20'],
            'amount'       => $this->formatAmount($amount, 6),
            'feeLimit'     => $feeLimit,
            'signatureId'  => $signatureId,
        ];

        if ($hdIndex !== null) { $payload['index'] = $hdIndex; }

        $response = $this->post('/v3/tron/trc20/transaction', $payload);
        return $response['txId'] ?? $response['signatureId'] ?? '';
    }

    public function sendUsdt(
        string $chain,
        string $toAddress,
        $amount,
        string $signatureId,
        int    $nonce    = null,
        int    $hdIndex  = null,
        array  $fee      = [],
        int    $feeLimit = 100
    ): string {
        return match ($chain) {
            'TRC20' => $this->sendTrc20Usdt(
                $toAddress, $amount, $signatureId, $hdIndex, $feeLimit),
            'BEP20',
            'ERC20' => $this->sendEvmUsdt(
                $chain, $toAddress, $amount, $signatureId, $nonce, $hdIndex, $fee),
            default => throw new \InvalidArgumentException("Unsupported chain: {$chain}"),
        };
    }

    // ═══════════════════════════════════════════════════════════
    // KMS
    // ═══════════════════════════════════════════════════════════

    public function getKmsTransactionStatus(string $kmsId): array
    {
        try {
            $response = $this->get("/v3/kms/{$kmsId}");
            return [
                'id'        => $response['id'] ?? $kmsId,
                'tx_id'     => $response['txId'] ?? null,
                'completed' => $response['completed'] ?? false,
                'chain'     => $response['chain'] ?? null,
            ];
        } catch (\Exception $e) {
            Log::warning("getKmsTransactionStatus failed", \App\Support\LogSanitizer::sanitize([
                'kms_id' => $kmsId,
                'error'  => $e->getMessage(),
            ]));
            return ['id' => $kmsId, 'tx_id' => null, 'completed' => false];
        }
    }

    public function waitForKmsCompletion(
        string $kmsId,
        int    $timeout  = 300,
        int    $interval = 15
    ): ?string {
        $start = time();

        while (time() - $start < $timeout) {
            $status = $this->getKmsTransactionStatus($kmsId);

            if ($status['completed'] && $status['tx_id']) {
                return $status['tx_id'];
            }

            sleep($interval);
        }

        throw new \RuntimeException(
            "KMS tx {$kmsId} did not complete within {$timeout}s"
        );
    }

    // ═══════════════════════════════════════════════════════════
    // TRANSACTION DETAILS
    // ═══════════════════════════════════════════════════════════

    public function getEvmTransaction(string $chain, string $txHash): array
    {
        $response = $this->get('/v4/data/transactions/hash', [
            'chain'  => $this->v4Chain[$chain],
            'hashes' => $txHash,
        ]);

        if (is_array($response)) {
            $isList = array_values($response) === $response;
            return $isList ? $response : [$response];
        }

        return [$response];
    }

    public function getTronTransaction(string $txHash): array
    {
        return $this->get("/v3/tron/transaction/{$txHash}");
    }

    public function inspectTransactionState(string $chain, string $txHash): array
    {
        try {
            $payload = $chain === 'TRC20'
                ? $this->getTronTransaction($txHash)
                : ($this->getEvmTransaction($chain, $txHash)[0] ?? []);

            if ($chain === 'TRC20') {
                $contractRet = strtoupper((string) ($payload['ret'][0]['contractRet'] ?? ''));
                $blockNumber = $this->extractBlockNumber($payload);

                if ($contractRet === 'SUCCESS') {
                    return ['state' => 'confirmed', 'block_number' => $blockNumber, 'reason' => null];
                }

                if (in_array($contractRet, ['FAILED', 'REVERT', 'OUT_OF_ENERGY', 'NOT_ENOUGH_ENERGY', 'REJECTED'], true)) {
                    return ['state' => 'reverted', 'block_number' => $blockNumber, 'reason' => 'TRON transaction reverted or failed'];
                }

                if ($blockNumber !== null) {
                    return ['state' => 'confirmed', 'block_number' => $blockNumber, 'reason' => null];
                }

                return ['state' => 'pending', 'block_number' => null, 'reason' => 'TRON transaction has not been mined yet'];
            }

            if (!is_array($payload) || $payload === []) {
                return ['state' => 'ambiguous', 'block_number' => null, 'reason' => 'Transaction lookup returned an empty payload'];
            }

            $blockNumber = $this->extractBlockNumber($payload);
            $status      = strtolower((string) ($payload['status'] ?? ''));
            $error       = strtolower((string) ($payload['error'] ?? ''));

            if (!empty($payload['replacedByTxHash'])) {
                return ['state' => 'dropped', 'block_number' => null, 'reason' => 'Transaction was replaced by a newer transaction'];
            }

            if (in_array($status, ['0x0', 'reverted', 'failed', 'false', '0'], true)) {
                return ['state' => 'reverted', 'block_number' => $blockNumber, 'reason' => 'Transaction reverted on-chain'];
            }

            if (in_array($status, ['0x1', 'success', 'confirmed', 'true', '1'], true) || $blockNumber !== null) {
                return ['state' => 'confirmed', 'block_number' => $blockNumber, 'reason' => null];
            }

            if (str_contains($error, 'reorg')) {
                return ['state' => 'reorged', 'block_number' => null, 'reason' => 'Transaction was reorged out of the canonical chain'];
            }

            if (in_array($status, ['pending', 'submitted', 'broadcasted', 'queued'], true)) {
                return ['state' => 'pending', 'block_number' => null, 'reason' => 'Transaction is still pending'];
            }

            return ['state' => 'ambiguous', 'block_number' => $blockNumber, 'reason' => 'Transaction status could not be classified by the provider'];
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
            $state  = str_contains(strtolower($reason), 'reorg') ? 'reorged' : 'ambiguous';

            return ['state' => $state, 'block_number' => null, 'reason' => $reason];
        }
    }

    public function getTransactionBlock(string $chain, string $txHash): ?int
    {
        try {
            return $this->inspectTransactionState($chain, $txHash)['block_number'] ?? null;
        } catch (\Exception $e) {
            Log::warning("getTransactionBlock failed for {$txHash}: " . $e->getMessage());
            return null;
        }
    }

    private function extractBlockNumber(array $payload): ?int
    {
        foreach (['blockNumber', 'block_number'] as $field) {
            if (isset($payload[$field]) && $payload[$field] !== '') {
                return (int) $payload[$field];
            }
        }

        return null;
    }

    /**
     * Feature 3: Get native coin amount from transaction.
     * Used by ProcessTatumWebhook to extract BNB/TRX/ETH amount.
     */
    public function getNativeAmountFromTx(string $chain, string $txHash): string
    {
        try {
            if ($chain === 'TRC20') {
                $tx     = $this->getTronTransaction($txHash);
                $sunAmt = $tx['rawData']['contract'][0]['parameter']['value']['amount'] ?? '0';
                // Convert SUN to TRX (6 decimals)
                return MoneyService::div((string) $sunAmt, '1000000', 6);
            }

            // EVM: get value from transaction
            $c        = $this->v3Chain[$chain];
            $response = $this->get("/v3/{$c}/transaction/{$txHash}");
            $weiAmt   = $response['value'] ?? '0';
            // Convert wei to ETH/BNB (18 decimals)
            return MoneyService::div((string) $weiAmt, bcpow('10', '18', 0), 18);

        } catch (\Exception $e) {
            Log::warning("getNativeAmountFromTx failed for {$txHash}", [
                'error' => $e->getMessage(),
            ]);
            return '0';
        }
    }

    public function isTronTxSuccess(array $tx): bool
    {
        return ($tx['ret'][0]['contractRet'] ?? '') === 'SUCCESS';
    }

    // ═══════════════════════════════════════════════════════════
    // CHAIN HEIGHT
    // ═══════════════════════════════════════════════════════════

    public function getCurrentBlock(string $chain): int
    {
        return match ($chain) {
            'TRC20' => (int) $this->get('/v3/tron/info')['headBlockNumber'],
            'BEP20' => (int) ($this->get('/v3/bsc/info')['last_block'] ?? 0),
            'ERC20' => (int) ($this->get('/v3/ethereum/info')['last_block'] ?? 0),
        };
    }

    // ═══════════════════════════════════════════════════════════
    // WEBHOOK SIGNATURE
    // ═══════════════════════════════════════════════════════════

    public function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        $secret = config('services.tatum.webhook_hmac_secret');

        if (empty($secret)) {
            Log::critical('TATUM_WEBHOOK_HMAC_SECRET is not configured!');

            if (app()->isProduction()) {
                return false;
            }

            Log::warning('Allowing Tatum webhook without signature check (non-production)');
            return true;
        }

        if (empty($signature)) {
            Log::warning('Tatum webhook received without x-payload-hash header');
            return false;
        }

        // Tatum notification signatures use HMAC-SHA512 in x-payload-hash.
        $expected = hash_hmac('sha512', $rawBody, $secret);
        return hash_equals($expected, $signature);
    }

    // ═══════════════════════════════════════════════════════════
    // GAS INFO
    // ═══════════════════════════════════════════════════════════

    public function getEvmGasInfo(string $chain): array
    {
        try {
            return $this->estimateEvmTokenFee(
                $chain,
                config('services.tatum.gas_wallet_' . strtolower($chain)),
                config('services.tatum.main_wallet_' . strtolower($chain)),
                '1'
            );
        } catch (\Exception $e) {
            Log::warning("getEvmGasInfo failed for {$chain}: " . $e->getMessage());
            return [
                'gas_limit' => 65000,
                'gas_price'  => $chain === 'BEP20' ? 5 : 20,
            ];
        }
    }

    public function getTronEnergyInfo(string $address): array
    {
        try {
            $account = $this->get("/v3/tron/account/{$address}");
            return [
                'free_net_limit'    => $account['freeNetLimit'] ?? 600,
                'bandwidth'         => $account['bandwidth'] ?? 0,
                'energy_required'   => 14895,
                'bandwidth_required'=> 268,
                'trx_per_energy'    => 0.00042,
            ];
        } catch (\Exception $e) {
            return [
                'energy_required'   => 14895,
                'bandwidth_required'=> 268,
                'trx_per_energy'    => 0.00042,
            ];
        }
    }

    // ═══════════════════════════════════════════════════════════
    // HELPERS
    // ═══════════════════════════════════════════════════════════

    private function formatAmount($amount, int $decimals): string
    {
        return MoneyService::formatToDecimals($amount, $decimals);
    }

    public function getUsdtContract(string $chain): string
    {
        return $this->usdtContracts[$chain]
            ?? throw new \InvalidArgumentException("Unknown chain: {$chain}");
    }

    public function getUsdtDecimals(string $chain): int
    {
        return $this->usdtDecimals[$chain] ?? 6;
    }

    /**
     * Feature 3: Get native token decimals per chain.
     */
    public function getNativeDecimals(string $chain): int
    {
        return $this->nativeDecimals[$chain] ?? 18;
    }

    /**
     * Feature 3: Get native token symbol per chain.
     */
    public function getNativeToken(string $chain): string
    {
        return $this->nativeToken[$chain]
            ?? throw new \InvalidArgumentException("Unknown chain: {$chain}");
    }

    /**
     * Feature 3: Check if a currency is a native coin.
     */
    public static function isNativeCoin(string $currency): bool
    {
        return in_array(strtoupper($currency), ['BNB', 'TRX', 'ETH']);
    }

    /**
     * Feature 3: Get chain for native coin currency.
     */
    public function getChainForCurrency(string $currency): string
    {
        $map = [
            'BNB'  => 'BEP20',
            'TRX'  => 'TRC20',
            'ETH'  => 'ERC20',
            'USDT' => null,
        ];

        return $map[strtoupper($currency)]
            ?? throw new \InvalidArgumentException("Cannot determine chain for currency: {$currency}");
    }

    /**
     * Feature 3: Get token decimals for any currency.
     */
    public function getTokenDecimals(string $currency, ?string $chain = null): int
    {
        return match (strtoupper($currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> $chain ? ($this->usdtDecimals[$chain] ?? 6) : 6,
            'INR'        => 2,
            default      => 6,
        };
    }

    // ═══════════════════════════════════════════════════════════
    // HTTP LAYER
    // ═══════════════════════════════════════════════════════════

    private function get(string $endpoint, array $query = []): array
    {
        $url     = $this->baseUrl . $endpoint;
        $request = Http::withHeaders(['x-api-key' => $this->apiKey])->timeout(30);

        $response = empty($query)
            ? $request->get($url)
            : $request->get($url, $query);

        if ($response->failed()) {
            Log::error("Tatum GET failed: {$endpoint}", \App\Support\LogSanitizer::sanitize([
                'status' => $response->status(),
                'body'   => $response->body(),
                'query'  => $query,
            ]));
            throw new \RuntimeException(
                "Tatum API error [{$response->status()}] {$endpoint}: " . $response->body()
            );
        }

        return $response->json() ?? [];
    }

    private function getRaw(string $endpoint): string
    {
        $response = Http::withHeaders(['x-api-key' => $this->apiKey])
            ->timeout(30)
            ->get($this->baseUrl . $endpoint);

        if ($response->failed()) {
            throw new \RuntimeException(
                "Tatum API error [{$response->status()}] {$endpoint}: " . $response->body()
            );
        }

        return trim($response->body());
    }

    private function post(string $endpoint, array $data): array
    {
        $response = Http::withHeaders([
            'x-api-key'    => $this->apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(30)->post($this->baseUrl . $endpoint, $data);

        if ($response->failed()) {
            Log::error("Tatum POST failed: {$endpoint}", \App\Support\LogSanitizer::sanitize([
                'status' => $response->status(),
                'body'   => $response->body(),
                'data'   => $data,
            ]));
            throw new \RuntimeException(
                "Tatum API error [{$response->status()}] {$endpoint}: " . $response->body()
            );
        }

        return $response->json() ?? [];
    }

    private function put(string $endpoint, array $data): void
    {
        $response = Http::withHeaders([
            'x-api-key'    => $this->apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(30)->put($this->baseUrl . $endpoint, $data);

        if ($response->failed()) {
            Log::error("Tatum PUT failed: {$endpoint}", \App\Support\LogSanitizer::sanitize([
                'status' => $response->status(),
                'body'   => $response->body(),
            ]));
            throw new \RuntimeException(
                "Tatum API error [{$response->status()}] {$endpoint}: " . $response->body()
            );
        }
    }

    private function delete(string $endpoint): void
    {
        Http::withHeaders(['x-api-key' => $this->apiKey])
            ->timeout(30)
            ->delete($this->baseUrl . $endpoint);
    }
}