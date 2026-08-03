<?php

namespace Tests\Unit;

use App\Models\MainWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ValidateTatumSandboxCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_passes_when_tatum_is_reachable_and_wallet_is_available(): void
    {
        config([
            'services.tatum.api_key' => 'tatum-test-key',
            'services.tatum.base_url' => 'https://api.tatum.io',
            'services.tatum.webhook_hmac_secret' => 'secret',
        ]);

        foreach ([
            ['BEP20', 'BNB', '0xabc', 'sig-bnb'],
            ['TRC20', 'TRX', 'TRabc', 'sig-trx'],
            ['ERC20', 'ETH', '0xethabc', 'sig-eth'],
        ] as [$chain, $token, $address, $signatureId]) {
            MainWallet::create([
                'uuid' => '00000000-0000-0000-0000-' . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT),
                'label' => 'Main-' . $chain . '-01',
                'chain' => $chain,
                'native_token' => $token,
                'address' => $address,
                'tatum_signature_id' => $signatureId,
                'signature_type' => 'private_key',
                'assigned_merchant_count' => 0,
                'max_merchant_capacity' => 200,
                'pending_sweep_in_count' => 0,
                'pending_payout_count' => 0,
                'cached_usdt_balance' => 0,
                'cached_native_balance' => 0,
                'low_native_balance_alert' => $chain === 'TRC20' ? 50 : 0.05,
                'fee_sweep_threshold_usdt' => 100,
                'status' => 'active',
                'priority' => 0,
            ]);
        }

        Http::fake([
            'https://api.tatum.io/v3/ethereum/info' => Http::response(['last_block' => 12345], 200),
        ]);

        $this->artisan('tatum:preflight')
            ->expectsOutputToContain('Tatum API reachability check passed via https://api.tatum.io/v3/ethereum/info.')
            ->assertExitCode(0);
    }

    public function test_it_bootstraps_main_wallet_from_environment_values_when_missing(): void
    {
        config([
            'services.tatum.api_key' => 'tatum-test-key',
            'services.tatum.base_url' => 'https://api.tatum.io',
            'services.tatum.webhook_hmac_secret' => 'secret',
        ]);

        putenv('TATUM_MAIN_WALLET_BEP20=0xbootstrap');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_BEP20=sig-bootstrap');
        putenv('TATUM_MAIN_WALLET_TRC20=TRbootstrap');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_TRC20=sig-trx');
        putenv('TATUM_MAIN_WALLET_ERC20=0xethbootstrap');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_ERC20=sig-eth');

        Http::fake([
            'https://api.tatum.io/v3/ethereum/info' => Http::response(['last_block' => 777], 200),
        ]);

        $this->artisan('tatum:preflight')
            ->assertExitCode(0);

        $this->assertDatabaseHas('main_wallets', [
            'chain' => 'BEP20',
            'address' => '0xbootstrap',
            'tatum_signature_id' => 'sig-bootstrap',
        ]);

        putenv('TATUM_MAIN_WALLET_BEP20');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_BEP20');
        putenv('TATUM_MAIN_WALLET_TRC20');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_TRC20');
        putenv('TATUM_MAIN_WALLET_ERC20');
        putenv('TATUM_MAIN_WALLET_SIGNATURE_ID_ERC20');
    }
}
