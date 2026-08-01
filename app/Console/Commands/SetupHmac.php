<?php
// app/Console/Commands/SetupHmac.php

namespace App\Console\Commands;

use App\Services\TatumService;
use Illuminate\Console\Command;

class SetupHmac extends Command
{
    protected $signature   = 'kms:setup-hmac';
    protected $description = 'Send HMAC secret to Tatum for webhook signature verification';

    public function handle(TatumService $tatumService): void
    {
        $secret = config('services.tatum.webhook_hmac_secret');

        if (!$secret) {
            $this->error('TATUM_WEBHOOK_HMAC_SECRET not set in .env');
            $this->error('Add it first, then run this command again.');
            return;
        }

        $this->info('Sending HMAC secret to Tatum...');
        $this->info('Secret preview: ' . substr($secret, 0, 8) . '...');

        try {
            $tatumService->setWebhookHmacSecret($secret);

            $this->info('✅ Done. Tatum will now include x-payload-hash');
            $this->info('   on every webhook, signed with your secret.');
            $this->newLine();
            $this->info('Verification in TatumController:');
            $this->info('  hash_hmac(sha256, rawBody, TATUM_WEBHOOK_HMAC_SECRET)');
            $this->info('  must equal x-payload-hash header value');

        } catch (\Exception $e) {
            $this->error('Failed: ' . $e->getMessage());
        }
    }
}