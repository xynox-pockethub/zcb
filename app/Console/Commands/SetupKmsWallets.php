<?php
// app/Console/Commands/SetupKmsWallets.php

namespace App\Console\Commands;

use App\Models\HdWalletMasterKey;
use App\Models\MainWallet;
use App\Models\GasWallet;
use App\Models\TreasuryWallet;
use App\Services\TatumService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SetupKmsWallets extends Command
{
    protected $signature   = 'kms:setup';
    protected $description = 'Seed wallet records after KMS import via storemanagedwallet/storemanagedprivatekey';

    // ─── KMS Command Reference ────────────────────────────────
    //
    // MNEMONIC (HD wallet — storemanagedwallet):
    //   docker run -it --env-file .env \
    //     -v $HOME/.tatumrc:/home/node/.tatumrc \
    //     tatumio/tatum-kms storemanagedwallet BSC
    //
    //   → Prompts for mnemonic (paste from Tatum /v3/bsc/wallet response)
    //   → Returns: { "signatureId": "...", "xpub": "..." }
    //   → signatureId TYPE = mnemonic
    //   → When used in a tx: MUST include "index" field
    //   → Use for: hd_wallet_master_keys (HD wallets need index per payment)
    //
    // PRIVATE KEY (single address — storemanagedprivatekey):
    //   docker run -it --env-file .env \
    //     -v $HOME/.tatumrc:/home/node/.tatumrc \
    //     tatumio/tatum-kms storemanagedprivatekey BSC
    //
    //   → Prompts for private key
    //   → Returns: { "signatureId": "..." }
    //   → signatureId TYPE = private_key
    //   → When used in a tx: NO index field needed
    //   → Use for: main_wallets, gas_wallets, treasury_wallets
    // ─────────────────────────────────────────────────────────

    private array $nativeTokens = [
        'BEP20' => 'BNB',
        'TRC20' => 'TRX',
        'ERC20' => 'ETH',
    ];

    public function handle(): void
    {
        $this->newLine();
        $this->info('╔══════════════════════════════════════════════╗');
        $this->info('║         Tatum KMS Wallet Setup               ║');
        $this->info('╚══════════════════════════════════════════════╝');
        $this->newLine();

        $this->warn('BEFORE RUNNING THIS:');
        $this->warn('1. Tatum KMS daemon must be installed');
        $this->warn('2. Run storemanagedwallet for each HD master key');
        $this->warn('3. Run storemanagedprivatekey for each main/gas/treasury wallet');
        $this->warn('4. Have all signatureIds ready from those commands');
        $this->newLine();

        $this->printKmsCommands();

        if (!$this->confirm('Have you completed all KMS imports? Ready to continue?')) {
            $this->info('Exiting. Run again when KMS imports are done.');
            return;
        }

        $this->newLine();

        $this->setupHdMasterKeys();
        $this->setupGasWallets();
        $this->setupTreasuryWallets();
        $this->setupMainWallets();
        $this->setupWebhookHmac();

        $this->newLine();
        $this->info('╔══════════════════════════════════════════════╗');
        $this->info('║            Setup Complete ✅                 ║');
        $this->info('╚══════════════════════════════════════════════╝');
        $this->newLine();
        $this->warn('⚠️  CRITICAL: Backup /opt/tatum-kms/wallet.dat NOW!');
        $this->warn('   Loss of wallet.dat = permanent loss of all funds.');
    }

    // ─── Print KMS Commands Reference ────────────────────────

    private function printKmsCommands(): void
    {
        $this->info('─── KMS COMMANDS TO RUN FIRST ──────────────────────────');
        $this->newLine();

        $this->info('HD Master Keys (storemanagedwallet — mnemonic type):');
        foreach (['BSC', 'TRON', 'ETH'] as $chain) {
            $this->line("  docker run -it --env-file .env \\");
            $this->line("    -v \$HOME/.tatumrc:/home/node/.tatumrc \\");
            $this->line("    tatumio/tatum-kms storemanagedwallet {$chain}");
            $this->line("  # Returns: { signatureId, xpub } — verify xpub matches DB");
            $this->newLine();
        }

        $this->info('Main/Gas/Treasury Wallets (storemanagedprivatekey — private key type):');
        $this->line("  docker run -it --env-file .env \\");
        $this->line("    -v \$HOME/.tatumrc:/home/node/.tatumrc \\");
        $this->line("    tatumio/tatum-kms storemanagedprivatekey BSC");
        $this->line("  # Returns: { signatureId } — no index needed in txs");
        $this->newLine();

        $this->info('─── DAEMON START (after setup) ─────────────────────────');
        $this->line("  docker run -d \\");
        $this->line("    --env-file .env \\");
        $this->line("    --restart unless-stopped \\");
        $this->line("    -v \$HOME/.tatumrc:/home/node/.tatumrc \\");
        $this->line("    tatumio/tatum-kms daemon \\");
        $this->line("      --externalUrl=" . config('app.url') . "/kms-approve \\");
        $this->line("      --chain=ETH,BSC,TRON \\");
        $this->line("      --period=5");
        $this->newLine();
        $this->info('────────────────────────────────────────────────────────');
        $this->newLine();
    }

    // ─── HD Master Keys ───────────────────────────────────────

    private function setupHdMasterKeys(): void
    {
        $this->info('=== Step 1: HD Wallet Master Keys ===');
        $this->info('Type: mnemonic (storemanagedwallet)');
        $this->info('Index IS required in transactions for these.');
        $this->newLine();

        $chainMap = [
            'BEP20' => 'BSC',
            'TRC20' => 'TRON',
            'ERC20' => 'ETH',
        ];

        foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
            $existing = HdWalletMasterKey::where('chain', $chain)->first();

            if ($existing && $existing->tatum_signature_id) {
                $this->line("  {$chain}: already configured (signatureId set) — skipping");
                $this->line("    xpub: " . substr($existing->xpub, 0, 20) . '...');
                continue;
            }

            $this->info("  {$chain} Master Key:");

            $xpub = $this->ask(
                "    xpub (from original /v3/{$chainMap[$chain]}/wallet API call)"
            );

            $signatureId = $this->ask(
                "    signatureId (from: storemanagedwallet {$chainMap[$chain]})"
            );

            // Verify xpub returned by KMS matches what we have
            $this->warn(
                "    ⚠️  Verify: the xpub KMS returned from storemanagedwallet" .
                " should match the xpub above."
            );
            $this->warn(
                "    If they don't match, you pasted the wrong mnemonic."
            );

            $confirmed = $this->confirm("    xpub matches what KMS returned?");

            if (!$confirmed) {
                $this->error("    Mismatch detected! Re-run storemanagedwallet with correct mnemonic.");
                $this->error("    Skipping {$chain} master key.");
                continue;
            }

            HdWalletMasterKey::updateOrCreate(
                ['chain' => $chain],
                [
                    'xpub'               => $xpub,
                    'tatum_signature_id' => $signatureId,
                    'signature_type'     => 'mnemonic',
                    'current_index'      => 0,
                    'is_active'          => true,
                ]
            );

            $this->info("  ✅ {$chain} master key saved");
            $this->newLine();
        }
    }

    // ─── Gas Wallets ──────────────────────────────────────────

    private function setupGasWallets(): void
    {
        $this->info('=== Step 2: Gas Wallets ===');
        $this->info('Type: private_key (storemanagedprivatekey)');
        $this->info('Index NOT needed in transactions for these.');
        $this->newLine();

        foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
            $existing = GasWallet::where('chain', $chain)->first();

            if ($existing && $existing->tatum_signature_id) {
                $this->line("  {$chain}: already configured — skipping");
                $this->line("    address: {$existing->address}");
                continue;
            }

            $this->info("  {$chain} Gas Wallet:");

            $address = $this->ask("    Wallet address");
            $signatureId = $this->ask(
                "    signatureId (from: storemanagedprivatekey {$this->kmsChain($chain)})"
            );

            GasWallet::updateOrCreate(
                ['chain' => $chain],
                [
                    'native_token'               => $this->nativeTokens[$chain],
                    'address'                    => $address,
                    'tatum_signature_id'         => $signatureId,
                    'signature_type'             => 'private_key',
                    'cached_native_balance'      => 0,
                    'low_balance_alert_threshold'=> match ($chain) {
                        'BEP20' => 0.5,
                        'TRC20' => 100,
                        'ERC20' => 0.1,
                    },
                    'is_active' => true,
                ]
            );

            $this->info("  ✅ {$chain} gas wallet saved");
            $this->newLine();
        }
    }

    // ─── Treasury Wallets ─────────────────────────────────────

    private function setupTreasuryWallets(): void
    {
        $this->info('=== Step 3: Treasury Wallets ===');
        $this->info('Type: private_key (storemanagedprivatekey)');
        $this->newLine();

        foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
            $existing = TreasuryWallet::where('chain', $chain)->first();

            if ($existing && $existing->tatum_signature_id) {
                $this->line("  {$chain}: already configured — skipping");
                $this->line("    address: {$existing->address}");
                continue;
            }

            $this->info("  {$chain} Treasury Wallet:");

            $address     = $this->ask("    Wallet address");
            $signatureId = $this->ask(
                "    signatureId (from: storemanagedprivatekey {$this->kmsChain($chain)})"
            );

            TreasuryWallet::updateOrCreate(
                ['chain' => $chain],
                [
                    'uuid'                   => Str::uuid(),
                    'label'                  => "Treasury-{$chain}",
                    'native_token'           => $this->nativeTokens[$chain],
                    'address'                => $address,
                    'tatum_signature_id'     => $signatureId,
                    'signature_type'         => 'private_key',
                    'cached_usdt_balance'    => 0,
                    'low_balance_alert_usdt' => 1000,
                    'is_active'              => true,
                ]
            );

            $this->info("  ✅ {$chain} treasury wallet saved");
            $this->newLine();
        }
    }

    // ─── Main Wallets ─────────────────────────────────────────

    private function setupMainWallets(): void
    {
        $this->info('=== Step 4: Main Wallets ===');
        $this->info('Type: private_key (storemanagedprivatekey)');
        $this->info('Add at least 1 per chain. Press Enter with blank address to stop.');
        $this->newLine();

        foreach (['BEP20', 'TRC20', 'ERC20'] as $chain) {
            $this->info("  {$chain} Main Wallets:");

            $existing = MainWallet::where('chain', $chain)->count();
            if ($existing > 0) {
                $this->line("    {$existing} wallet(s) already exist for {$chain}");
                if (!$this->confirm("    Add more?", false)) {
                    $this->newLine();
                    continue;
                }
            }

            $index = $existing + 1;

            while (true) {
                $label   = "Main-{$chain}-" . str_pad($index, 2, '0', STR_PAD_LEFT);
                $address = $this->ask("    [{$label}] address (blank to stop)");

                if (empty($address)) {
                    break;
                }

                $signatureId = $this->ask(
                    "    [{$label}] signatureId (from: storemanagedprivatekey {$this->kmsChain($chain)})"
                );

                MainWallet::create([
                    'uuid'                     => Str::uuid(),
                    'label'                    => $label,
                    'chain'                    => $chain,
                    'native_token'             => $this->nativeTokens[$chain],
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
                ]);

                $this->info("    ✅ {$label} created");
                $index++;
            }

            $this->newLine();
        }
    }

    // ─── Webhook HMAC ─────────────────────────────────────────

    private function setupWebhookHmac(): void
    {
        $this->info('=== Step 5: Tatum Webhook HMAC Secret ===');
        $this->newLine();

        $hmacSecret = config('services.tatum.webhook_hmac_secret');

        if (!$hmacSecret) {
            $this->warn('  TATUM_WEBHOOK_HMAC_SECRET not set in .env');
            $this->warn('  Set it, then run: php artisan kms:setup-hmac');
            $this->newLine();
            return;
        }

        $this->info('  HMAC secret found in .env: ' . substr($hmacSecret, 0, 8) . '...');

        if ($this->confirm('  Send HMAC secret to Tatum now? (PUT /v4/subscription)')) {
            try {
                app(TatumService::class)->setWebhookHmacSecret($hmacSecret);
                $this->info('  ✅ HMAC secret sent to Tatum');
                $this->info('  Tatum will now sign webhooks with x-payload-hash header');
            } catch (\Exception $e) {
                $this->error('  Failed: ' . $e->getMessage());
                $this->warn('  Run manually: php artisan kms:setup-hmac');
            }
        }

        $this->newLine();
    }

    // ─── Helper ───────────────────────────────────────────────

    private function kmsChain(string $chain): string
    {
        return match ($chain) {
            'BEP20' => 'BSC',
            'TRC20' => 'TRON',
            'ERC20' => 'ETH',
        };
    }
}