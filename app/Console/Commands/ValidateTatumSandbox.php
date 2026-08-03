<?php

namespace App\Console\Commands;

use App\Models\MainWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ValidateTatumSandbox extends Command
{
    protected $signature = 'tatum:preflight';
    protected $description = 'Validate Tatum sandbox connectivity and the wallet/KMS prerequisites for live native payouts.';

    public function handle(): int
    {
        $this->info('Checking Tatum sandbox prerequisites for native merchant withdrawals...');

        $errors = [];
        $warnings = [];

        $apiKey = config('services.tatum.api_key');
        $baseUrl = rtrim((string) config('services.tatum.base_url', 'https://api.tatum.io'), '/');

        if (blank($apiKey)) {
            $errors[] = 'TATUM_API_KEY is not configured.';
        }

        if (blank($baseUrl)) {
            $errors[] = 'TATUM_BASE_URL is not configured.';
        }

        if (blank(config('services.tatum.webhook_hmac_secret'))) {
            $warnings[] = 'TATUM_WEBHOOK_HMAC_SECRET is not configured; webhook verification will be skipped in non-production.';
        }

        if (!empty($errors)) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            if (!empty($warnings)) {
                foreach ($warnings as $warning) {
                    $this->warn($warning);
                }
            }

            return self::FAILURE;
        }

        $this->info("Tatum API base URL: {$baseUrl}");

        try {
            $probe = $this->probeTatumConnectivity($baseUrl, $apiKey);

            if ($probe['ok']) {
                $this->info('Tatum API reachability check passed via ' . $probe['endpoint'] . '.');
            } else {
                $errors[] = 'Tatum API reachability check failed: ' . $probe['error'];
            }
        } catch (\Throwable $e) {
            $errors[] = 'Unable to reach Tatum API: ' . $e->getMessage();
        }

        try {
            $mainWallets = MainWallet::query()
                ->whereIn('chain', ['BEP20', 'TRC20', 'ERC20'])
                ->where('status', 'active')
                ->get();

            $this->info('Checking active main wallets for BNB/TRX/ETH payouts...');

            foreach ($this->mainWalletConfigMap() as $chain => $config) {
                $wallet = $mainWallets->firstWhere('chain', $chain);

                if (!$wallet) {
                    $wallet = $this->bootstrapMainWalletFromEnv($chain);
                }

                if (!$wallet) {
                    $errors[] = "No active MainWallet configured for {$chain} ({$config['token']}).";
                    continue;
                }

                if (blank($wallet->address)) {
                    $errors[] = "MainWallet for {$chain} is missing an address.";
                    continue;
                }

                if (blank($wallet->tatum_signature_id)) {
                    $errors[] = "MainWallet for {$chain} is missing a tatum_signature_id.";
                    continue;
                }

                $this->info("{$chain} main wallet ready: {$wallet->address} / signatureId present");
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Unable to inspect main_wallets table: ' . $e->getMessage();
        }

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        foreach ($errors as $error) {
            $this->error($error);
        }

        if (!empty($errors)) {
            $this->error('Live sandbox validation is blocked until the missing Tatum/KMS prerequisites are configured.');
            return self::FAILURE;
        }

        $this->info('All local prerequisites for live sandbox validation appear to be present.');
        $this->info('Next step: create a real sandbox payout or run a KMS-backed send from a funded test wallet.');

        return self::SUCCESS;
    }

    private function probeTatumConnectivity(string $baseUrl, string $apiKey): array
    {
        $candidates = [
            $baseUrl . '/v3/ethereum/info',
            $baseUrl . '/v3/eth/info',
            $baseUrl . '/v3/info',
            $baseUrl . '/v3/health',
        ];

        $lastError = null;

        foreach ($candidates as $candidate) {
            try {
                $response = Http::withHeaders(['x-api-key' => $apiKey])
                    ->timeout(20)
                    ->get($candidate);

                if ($response->successful()) {
                    return ['ok' => true, 'endpoint' => $candidate];
                }

                $lastError = "{$candidate} returned HTTP {$response->status()}: {$response->body()}";
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        return ['ok' => false, 'error' => $lastError ?: 'No candidate endpoints responded.'];
    }

    private function bootstrapMainWalletFromEnv(string $chain): ?MainWallet
    {
        $config = $this->mainWalletConfigMap()[$chain] ?? null;

        if (!$config) {
            return null;
        }

        $address = env($config['address_env']);
        $signatureId = env($config['signature_env']);

        if (blank($address) || blank($signatureId)) {
            return null;
        }

        $wallet = MainWallet::updateOrCreate(
            ['chain' => $chain],
            [
                'uuid'                     => Str::uuid(),
                'label'                    => "Main-{$chain}-01",
                'chain'                    => $chain,
                'native_token'             => $config['token'],
                'address'                  => $address,
                'tatum_signature_id'       => $signatureId,
                'signature_type'           => 'private_key',
                'assigned_merchant_count'  => 0,
                'max_merchant_capacity'    => 200,
                'pending_sweep_in_count'   => 0,
                'pending_payout_count'     => 0,
                'cached_usdt_balance'      => 0,
                'cached_native_balance'    => 0,
                'low_native_balance_alert' => match ($chain) {
                    'BEP20' => 0.05,
                    'TRC20' => 50,
                    'ERC20' => 0.05,
                },
                'fee_sweep_threshold_usdt' => 100,
                'status'                   => 'active',
                'priority'                 => 0,
            ]
        );

        $this->info("Seeded {$chain} main wallet from environment configuration.");

        return $wallet;
    }

    private function mainWalletConfigMap(): array
    {
        return [
            'BEP20' => [
                'token' => 'BNB',
                'address_env' => 'TATUM_MAIN_WALLET_BEP20',
                'signature_env' => 'TATUM_MAIN_WALLET_SIGNATURE_ID_BEP20',
            ],
            'TRC20' => [
                'token' => 'TRX',
                'address_env' => 'TATUM_MAIN_WALLET_TRC20',
                'signature_env' => 'TATUM_MAIN_WALLET_SIGNATURE_ID_TRC20',
            ],
            'ERC20' => [
                'token' => 'ETH',
                'address_env' => 'TATUM_MAIN_WALLET_ERC20',
                'signature_env' => 'TATUM_MAIN_WALLET_SIGNATURE_ID_ERC20',
            ],
        ];
    }
}
