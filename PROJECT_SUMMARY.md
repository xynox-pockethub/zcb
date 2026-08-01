PROJECT SUMMARY — Pass 1

1. Project Overview

The repository implements a crypto-first payment gateway platform focused on USDT flows and related on-chain operations. The codebase implements merchant onboarding and API-based payment creation, HD deposit address generation/management, webhook handling for Tatum events, sweep logic to move funds from HD deposit addresses to main wallets and treasury sweep logic, and KMS approval/polling flows for transactions created through Tatum KMS. Core actors visible in the code are merchants (merchant accounts and API keys), platform administrators, and customers who deposit funds. Money flow implemented in code: merchant creates a payment (deposit address assigned) → inbound on-chain event triggers Tatum webhook → webhook processing credits a merchant payment record → confirmed deposits are swept (gas/top-up and KMS signing) to main/treasury wallets and ledger entries are recorded → manual/automated payouts and conversions are supported (USDT ↔ INR conversion logic present in ExchangeService). The INR gateway is not implemented — per instructions this is not reported as a bug.

2. Tech Stack (from composer.json, package.json, and project files)

- PHP: ^8.2 (composer.json require)
- Laravel: ^12.0 (composer.json require)
- Queue driver (default in .env.example): database
- Cache store (default in .env.example): database (Redis configuration present but not enabled by default in example)
- Database: SQLite is the local test default in .env.example; migrations target MySQL-compatible schema; tests include MySQL-specific feature tests.
- Frontend: Vite + Tailwind + axios (package.json devDependencies)

Third-party PHP packages (composer.json):
- bacon/bacon-qr-code ^3.1 — used for QR code generation (2FA/merchant onboarding UI)
- pragmarx/google2fa-laravel ^3.0 — used for two-factor authentication flows (TwoFactorService, MerchantTwoFactorAuth model)
- laravel/framework ^12.0 — core framework
- laravel/tinker ^2.10.1 — dev REPL

Dev packages (noted because they affect tests/CI): fakerphp/faker, mockery/mockery, phpunit/phpunit (^11.5.50), nunomaduro/collision, laravel/pint, laravel/pail, laravel/sail.

Notes on infra/config: .env.example contains entries for REDIS and TATUM hints (commented KMS docker commands). CACHE_STORE default database suggests the application is configured to run without Redis in the default dev example; SystemSetting contains code to degrade gracefully if cache store doesn't support tags.

3. Project-specific folder tree (excludes stock Laravel files per scope rule)

app/
├── Support/
│   └── LogSanitizer.php
├── Services/
│   ├── WebhookService.php
│   ├── WalletService.php
│   ├── TwoFactorService.php
│   ├── TatumService.php
│   ├── SweepService.php
│   ├── SweepResolutionService.php
│   ├── SettlementTimingService.php
│   ├── RateService.php
│   ├── PayoutService.php
│   ├── PaymentService.php
│   ├── PartialPaymentService.php
│   ├── NotificationService.php
│   ├── MoneyService.php
│   ├── GasFeeService.php
│   ├── FeeSweepService.php
│   ├── FeeService.php
│   ├── ExchangeService.php
│   └── CreditQueueService.php
├── Providers/
│   └── AppServiceProvider.php
├── Models/
│   ├── WebhookLog.php
│   ├── User.php
│   ├── TreasuryWallet.php
│   ├── TreasurySweepBatch.php
│   ├── TreasuryLedger.php
│   ├── TatumWebhookEvent.php
│   ├── SystemSetting.php
│   ├── SettlementWalletLedger.php
│   ├── SettlementTimingDefault.php
│   ├── SettlementTimingAudit.php
│   ├── PlatformProfitTracker.php
│   ├── PayuWebhookEvent.php
│   ├── Payout.php
│   ├── PaymentOrder.php
│   ├── NotificationLog.php
│   ├── NonceTracker.php
│   ├── MerchantWithdrawalAddress.php
│   ├── MerchantWebhook.php
│   ├── MerchantTwoFactorAuth.php
│   ├── MerchantSettlementWallet.php
│   ├── MerchantSettlementTiming.php
│   ├── MerchantPhoneVerification.php
│   ├── MerchantPayoutSetting.php
│   ├── MerchantNotificationPreference.php
│   ├── MerchantMainWalletAssignment.php
│   ├── MerchantLoginHistory.php
│   ├── MerchantKycDocument.php
│   ├── MerchantKyc.php
│   ├── MerchantExchangeConfig.php
│   ├── MerchantEmailVerification.php
│   ├── MerchantBankAccount.php
│   ├── MerchantApiKey.php
│   ├── Merchant.php
│   ├── MainWallet.php
│   ├── InrTransaction.php
│   ├── InrPoolLedger.php
│   ├── InrPool.php
│   ├── HdWalletMasterKey.php
│   ├── HdDepositAddress.php
│   ├── GasWallet.php
│   ├── GasFeeTracker.php
│   ├── FeeLedger.php
│   ├── FeeConfiguration.php
│   ├── CreditQueue.php
│   ├── CreditBatch.php
│   ├── ConversionRate.php
│   ├── Conversion.php
│   ├── BlockchainTransaction.php
│   ├── ApiRequestLog.php
│   ├── AdminUser.php
│   └── AdminAuditLog.php
├── Jobs/
│   ├── UpdateGasFeeTracker.php
│   ├── UpdateConversionRates.php
│   ├── SweepHdToMain.php
│   ├── SweepFeesToTreasury.php
│   ├── SendNotification.php
│   ├── SendMerchantWebhook.php
│   ├── ProcessTatumWebhook.php
│   ├── ProcessFeeSweep.php
│   ├── ProcessCreditQueue.php
│   ├── PollKmsAndResolve.php
│   └── ConfirmTransaction.php
├── Console/
│   ├── Kernel.php
│   └── Commands/
│       ├── SetupKmsWallets.php
│       └── SetupHmac.php
├── Http/
│   ├── Requests/
│   │   ├── Merchant/
│   │   │   ├── WithdrawalRequest.php
│   │   │   ├── RegisterRequest.php
│   │   │   ├── LoginRequest.php
│   │   │   └── AddressRequest.php
│   │   ├── Api/
│   │   │   └── CreatePaymentRequest.php
│   │   └── Admin/
│   │       └── LoginRequest.php
│   ├── Middleware/
│   │   ├── MerchantAuthentication.php
│   │   ├── ApiAuthentication.php
│   │   └── AdminAuthentication.php
│   └── Controllers/
│       ├── Webhook/
│       │   ├── TatumController.php
│       │   └── KmsApprovalController.php
│       ├── Merchant/
│       │   ├── WebhookController.php
│       │   ├── WalletController.php
│       │   ├── SettlementWalletController.php
│       │   ├── SecurityController.php
│       │   ├── PayoutController.php
│       │   ├── PaymentController.php
│       │   ├── ExchangeController.php
│       │   ├── DashboardController.php
│       │   ├── AuthController.php
│       │   └── ApiKeyController.php
│       └── Api/
│           └── PaymentController.php
└── Http/Controllers/
    ├── Admin/
    │   ├── WalletController.php
    │   ├── MerchantController.php
    │   ├── DashboardController.php
    │   └── AuthController.php
    └── Controller.php

database/
├── database.sqlite
├── .gitignore
├── factories/
│   └── UserFactory.php
├── seeders/
│   └── DatabaseSeeder.php
└── migrations/
    ├── 0001_01_01_000001_create_users_table.php
    ├── 0001_01_01_000002_create_cache_table.php
    ├── 0001_01_01_000002_create_jobs_table.php
    ├── 2024_01_01_000001_create_merchants_table.php
    ├── 2024_01_01_000002_create_merchant_verifications_table.php
    ├── 2024_01_01_000003_create_merchant_security_table.php
    ├── 2024_01_01_000004_create_merchant_settings_table.php
    ├── 2024_01_01_000005_create_merchant_api_table.php
    ├── 2024_01_01_000006_create_settlement_timing_table.php
    ├── 2024_01_01_000007_create_credit_queue_table.php
    ├── 2024_01_01_000008_create_blockchain_wallets_table.php
    ├── 2024_01_01_000009_create_payment_tables.php
    ├── 2024_01_01_000010_create_financial_tables.php
    ├── 2024_01_01_000011_create_system_tables.php
    ├── 2024_01_01_000012_add_kms_ref_to_blockchain_transactions.php
    ├── 2024_01_01_000013_fix_api_secret_column.php
    ├── 2024_01_01_000014_add_payout_complete_ledger_type.php
    ├── 2026_07_28_000000_add_unique_index_kms_tx_ref.php
    └── 2026_07_28_000002_add_unique_index_tx_hash.php

routes/
├── api.php
├── admin.php
├── merchant.php
├── web.php
└── console.php

config/
├── app.php (project-customized entries present)
├── auth.php (project-specific additions)
├── cache.php (may contain project-specific defaults)
├── database.php
├── filesystems.php
├── google2fa.php
├── logging.php
├── mail.php
├── queue.php
├── services.php
└── session.php

root-files (project-specific)
├── composer.json
├── package.json
├── .env.example
├── PROJECT_SUMMARY.md (this file — being written)
├── AUDIT_FIX_LOG.md
└── tests/ (unit/feature tests present — not enumerated here)


-- End of Pass 1 collection


PASS 2 — Full File & Function Reference (partial)

The following entries document each file read in this pass. For each file: Purpose and a concise list of public and significant protected/private methods with what they do and where they are called from.

#### `app/Support/LogSanitizer.php`
**Purpose:** Centralized recursive sanitizer used before logging to redact sensitive keys and inline secrets from strings.

**Functions/Methods:**
- sanitize(mixed $value): mixed — Recursively sanitizes arrays and strings. Arrays are traversed and keys passed through sanitizeKey; strings are cleaned with sanitizeString regex replacements. Called anywhere logs are written to ensure secrets (api_key, secret, token, private_key, mnemonic) are not leaked (used extensively in controllers, services, and jobs).
- sanitizeKey(mixed $key): mixed — Replaces sensitive object keys with '[REDACTED]' when they match known sensitive substrings.
- sanitizeString(string $value): string — Applies regex rules to inline key=value or JSON-like pairs and redacts values. Safe default for arbitrary text.
- isSensitiveKey(string $key): bool — Detects sensitive-looking keys by substring match (key, secret, token, password, mnemonic, seed, private).


#### `app/Jobs/ProcessTatumWebhook.php`
**Purpose:** Background job that processes a persisted TatumWebhookEvent payload: maps event type, validates currency/address, finds associated PaymentOrder, and delegates business handling to PaymentService.

**Functions/Methods:**
- __construct(int $eventId, array $payload) — Stores job inputs.
- handle(TatumService $tatumService, PaymentService $paymentService): void — Loads TatumWebhookEvent by ID (defensive check), filters by subscriptionType === 'ADDRESS_EVENT' and currency 'USDT', finds matching PaymentOrder by deposit_address, and delegates to PaymentService methods: handleLatePayment or handlePaymentDetected. Marks event processed. Uses LogSanitizer for all log contexts.
- mapChain(string $chain): string — Normalizes chain names to TRC20/BEP20/ERC20. Used internally when interpreting payload.

Called from: Webhook controller which persists TatumWebhookEvent and dispatches this job onto 'webhooks' queue.


#### `app/Jobs/PollKmsAndResolve.php`
**Purpose:** Poll Tatum KMS for a signatureId → txId resolution. Updates BlockchainTransaction records and dispatches ConfirmTransaction when txId becomes available. Retries with delay/backoff; marks timeouts/errors.

**Functions/Methods:**
- __construct(...params...) — Captures KMS reference, chain, related IDs and retry/backoff settings.
- handle(TatumService $tatum) — Calls TatumService::getKmsTransactionStatus; if tx_id present, updates BlockchainTransaction.tx_hash and status then dispatches ConfirmTransaction; otherwise re-dispatches self with incremented attempt count or logs timeout and marks blockchain transaction kms_failed. Catches exceptions and re-dispatches with limited retries.

Called from: SweepService after broadcasting gas or sweep transactions which return a KMS signatureId instead of tx hash.


#### `app/Jobs/ConfirmTransaction.php`
**Purpose:** Poll chain (via TatumService) for block number and confirmations for a txHash. Updates BlockchainTransaction confirmations, and when required confirmations reached triggers next actions (e.g., continue sweep flow via SweepService).

**Functions/Methods:**
- __construct(string $chain, string $txHash, int $paymentOrderId, int $hdAddressId, int $mainWalletId, string $nextAction = '', ...)
- handle(TatumService $tatum) — Uses TatumService::getTransactionBlock or getTronTransaction to discover block; requests confirmations from WalletService; updates BlockchainTransaction rows; when confirmations >= required triggers nextAction (e.g., if nextAction == 'after_gas_confirm_sweep' it calls SweepService::sweepUsdt to proceed). Re-dispatches itself until maxAttempts or logs permanent failure.

Called from: PollKmsAndResolve upon txId resolution; also used by sweep flows to wait for confirmations.


#### `app/Jobs/SweepHdToMain.php`
**Purpose:** Job wrapper to perform a sweep from HD deposit address to platform main wallet via SweepService. Provides retries/backoff and failure handling alerting admins.

**Functions/Methods:**
- __construct(int $paymentOrderId)
- handle(SweepService $sweepService) — Loads PaymentOrder, early-exits if sweep_status not applicable, then calls SweepService::sweepHdToMain($paymentOrderId).
- failed(Throwable $exception) — On permanent failure, logs and marks PaymentOrder.sweep_status = 'failed' and calls NotificationService::alertAdmin.
- retryUntil/backoff — Configured timing values for retries.

Called from: PaymentService.handlePaymentConfirmed to start the sweep orchestration.


#### `app/Jobs/SweepFeesToTreasury.php` and `app/Jobs/ProcessFeeSweep.php`
**Purpose:** Orchestrate fee sweeps: SweepFeesToTreasury triggers FeeSweepService::sweepFeesToTreasury, and ProcessFeeSweep finalizes a batch after KMS resolves and confirmations arrive.

**Key methods:**
- SweepFeesToTreasury::handle(SweepService $sweepService) — Delegates to SweepService::sweepFeesToTreasury (which calls FeeSweepService internally).
- ProcessFeeSweep::handle(SweepService $sweepService) — Loads TreasurySweepBatch and delegates to SweepService::finalizeFeeSweepBatch to finalize ledger updates and treasury accounting.

Both jobs include failed() handlers that alert admins.


#### `app/Jobs/SendMerchantWebhook.php`
**Purpose:** Sends merchant-facing webhooks (HTTP POST) with retry scheduling, logs, and merchant failure tracking.

**Functions/Methods:**
- handle(): void — Loads WebhookLog entry, posts payload with X-Webhook-Signature header, marks success on 2xx; on failure calls handleFailure.
- handleFailure(WebhookLog $log, ?int $statusCode, string $body): void — Marks attempt as failed, increments merchant's consecutive failures, schedules retry with exponential delays (0,30,120,600,1800), creates a new WebhookLog for the next attempt, dispatches it. If attempts exceed 5, sends NotificationService alert to merchant.
- failed(Throwable $exception) — Logs permanent job failure.

Called from: WebhookService::dispatch which creates WebhookLog and dispatches this job.


#### `app/Jobs/ProcessCreditQueue.php`, `UpdateGasFeeTracker.php`, `UpdateConversionRates.php`
**Purpose:** Periodic/cron jobs for batch processing and updating external-rate/gas information. Use Cache locks to avoid overlapping runs.

**Key methods:**
- ProcessCreditQueue::handle(CreditQueueService $service) — Uses Cache::lock to ensure single worker, calls processDueBatches.
- UpdateGasFeeTracker::handle(GasFeeService $gasFeeService) — Uses Cache lock, calls gasFeeService->updateAll.
- UpdateConversionRates::handle(RateService $rateService) — Uses Cache lock, calls rateService->updateRates and logs results; alerts admin on failure.


#### `app/Services/TatumService.php` (selected methods)
**Purpose:** Encapsulates HTTP calls to Tatum (v3/v4), provides HD derivation, balances, sending native/token transfers, KMS polling, transaction lookups, gas estimation, and webhook signature verification.

**Notable public methods (summarized):**
- __construct() — Loads base URL and API key from config/services.php.
- deriveAddress(string $chain, string $xpub, int $index): string — Calls GET /v3/{chain}/address/{xpub}/{index} and returns 'address'.
- subscribeToAddress(string $chain, string $address, string $webhookUrl): string — POST /v4/subscription and returns id.
- setWebhookHmacSecret(string $secret): void — PUT /v4/subscription to set HMAC secret.
- cancelSubscription(string $subscriptionId): void — DELETE /v4/subscription/{id} with defensive logging.
- getUsdtBalance(string $chain, string $address): string — Routes to TRC20/EVM handlers, returns formatted MoneyService strings (6 or 18 decimals where appropriate).
- getNativeBalance(string $chain, string $address): string — Returns native token balances using v3 endpoints.
- getEvmNonce(string $chain, string $address): int — Uses getRaw for nonce counters (plain text responses) and casts to int.
- estimateEvmTokenFee(...): array — POST /v3/blockchain/estimate returns gas_limit & gas_price.
- sendNativeEvm/sendNativeTrx/sendEvmUsdt/sendTrc20Usdt — send functions return txId or signatureId (KMS). All use MoneyService format helpers.
- getKmsTransactionStatus(string $kmsId): array — Normalizes response shape to array with id, tx_id, completed, chain; logs and returns defaults on error.
- waitForKmsCompletion(string $kmsId,...): ?string — Polling loop that calls getKmsTransactionStatus until tx_id available or times out (throws on timeout).
- getEvmTransaction(string $chain, string $txHash): array — Calls /v4/data/transactions/hash and normalizes result to numeric-list array; ensures callers get stable shape.
- getTransactionBlock(string $chain, string $txHash): ?int — Returns block number by inspecting EVM effects or TRON tx.
- verifyWebhookSignature(string $rawBody, string $signature): bool — Validates HMAC-SHA256 x-payload-hash using config('services.tatum.webhook_hmac_secret'); rejects when secret absent in production.

**HTTP helpers (internal):**
- get(string $endpoint, array $query = []): array — Performs GET, logs sanitized error on non-2xx, returns decoded JSON or [] when null. Callers must normalize shape where needed.
- getRaw(string $endpoint): string — For plain text endpoints.
- post/put/delete helpers — wrap HTTP calls with error logging and LogSanitizer.

Notes: The TatumService uses MoneyService consistently to format amounts. get() returns decoded JSON as-is; getEvmTransaction and getKmsTransactionStatus normalize shapes for stable callers.


#### `app/Services/PaymentService.php` (selected methods)
**Purpose:** Central business service handling payment order lifecycle: creation, detection, confirmation, partial/late payments, fee recording, and initiating sweeps and credit batches.

**Notable public methods:**
- createUsdtOrder(Merchant $merchant, array $data): PaymentOrder — Formats amounts with MoneyService, calculates fee and gas amounts, creates PaymentOrder in a DB transaction, reserves/creates HD deposit address via WalletService::generateDepositAddress, logs sanitized info, returns fresh order. Handles required confirmations and expiry.
- handlePaymentDetected(PaymentOrder $order, string $txHash, $receivedAmount, int $blockNumber): void — Validates amount vs tolerance using MoneyService arithmetic, handles partial payments via PartialPaymentService, uses DB transaction + lockForUpdate to idempotently create BlockchainTransaction and increment merchant settlement wallet pending balance; dispatches webhook event outside transaction.
- handlePaymentConfirmed(PaymentOrder $order): void — Locked DB transaction to finalize order: mark confirmed, create CreditBatch/CreditQueue entries, record fees via FeeService, update order sweep status and dispatch SweepHdToMain job; sends webhook and notifications.
- acceptPartialPayment/handleLatePayment/expireOrder — Helper flows for partial/late/expiry transitions.

Notes: PaymentService is large, coordinates many models/services (noted as multi-responsibility). It uses LogSanitizer extensively and MoneyService for arithmetic and precision.


#### `app/Services/SweepService.php` (selected methods)
**Purpose:** Orchestrates sweep flows: gas funding, HD→main USDT sweeps, fee sweeps to treasury, and finalization steps; creates BlockchainTransaction records and dispatches Poll/Confirm jobs.

**Notable public methods:**
- sweepHdToMain(int $paymentOrderId): void — High-level orchestrator: loads order/hdAddress/mainWallet/gasWallet, checks balance vs threshold, sends gas (sendGasToHdAddress), dispatches PollKmsAndResolve for KMS resolution to continue sweep asynchronously. Wraps error handling and retries via SweepHdToMain job.
- sendGasToHdAddress(PaymentOrder $order, HdDepositAddress $hdAddress, GasWallet $gasWallet): string — Calculates native gas amount and fee, calls TatumService::sendNative, creates BlockchainTransaction with kms_tx_ref, updates order.sweep_status to gas_sent, decrements gas wallet cached balance, returns txRef.
- sweepUsdt(PaymentOrder $order, HdDepositAddress $hdAddress, MainWallet $mainWallet, $balance): string — Estimates token fee, obtains nonce (NonceTracker), calls TatumService::sendUsdt with hdIndex for mnemonic master keys, creates BlockchainTransaction with kms_tx_ref, updates order.sweep_status, logs sanitized info.
- resolveTxId, waitForConfirmation, verifyOnChain, finalizeSweep, sweepFeesToTreasury, finalizeFeeSweepBatch — helpers delegating to SweepResolutionService and FeeSweepService. Uses MoneyService for balance arithmetic and WalletService helpers for nonces.

Notes: SweepService intentionally avoids blocking waits by queuing PollKmsAndResolve/ConfirmTransaction. It stores kms_tx_ref early to maintain idempotency and DB-level uniqueness.


#### `app/Services/SweepResolutionService.php`
**Purpose:** Encapsulates KMS polling and on-chain verification logic; used by SweepService and FeeSweepService to resolve KMS refs to final tx hashes and to wait for confirmations.

**Key methods:**
- resolveTxId(string $chain, string $txRef, string $txType = ''): string — If txRef already looks like txId, updates DB; otherwise calls TatumService::waitForKmsCompletion and then updates BlockchainTransaction and PaymentOrder tx_hash fields accordingly.
- waitForConfirmation(string $chain, string $txHash, int $timeout = 600): void — Polls chain until required confirmations reached, updates BlockchainTransaction confirmations/status, throws on timeout unless verifyOnChain says tx actually confirmed.
- verifyOnChain(string $chain, string $txHash): bool — Uses TatumService to check block/confirmations and returns boolean; used to avoid false negatives when KMS reports failure.


#### `app/Services/FeeSweepService.php` and `app/Services/FeeService.php`
**Purpose:** FeeSweepService computes and submits aggregated fee sweeps from main wallets to treasury wallets (creates TreasurySweepBatch and BlockchainTransaction with kms_tx_ref, then dispatches ProcessFeeSweep). FeeService records fee ledger entries and platform profit tracker rows.

**Notable behaviors:**
- Uses MoneyService::add/sub/compare to sum FeeLedger entries and compare on-chain balances safely.
- Creates TreasurySweepBatch inside DB transaction and posts sendUsdt; then ProcessFeeSweep finalizes when KMS resolves.
- FeeService::recordFees creates FeeLedger and PlatformProfitTracker entries for customer gas fee and platform fee, guarded by MoneyService.compare checks.


#### `app/Services/MoneyService.php`
**Purpose:** BCMath-backed helper for precise monetary arithmetic and formatting. Central to preventing floating point rounding errors in financial flows.

**Functions/Methods:**
- normalizeAmount(mixed $amount): string — Converts floats/ints/strings to normalized numeric strings; validates numeric.
- add/sub/mul/div(mixed $a, mixed $b, int $decimals = 6): string — Performs bc math with adequate scale and returns formatted string with provided decimals.
- percent(mixed $amount, mixed $pct, int $decimals = 6): string — Calculates percentage using BCMath.
- formatToDecimals(mixed $amount, int $decimals = 6): string — Returns string with exact decimal places.
- toAtomic/fromAtomic — Convert to/from integer atomic units.
- compare(mixed $a, mixed $b, int $scale = 6): int — Wrapper around bccomp to compare amounts.


#### `app/Services/WalletService.php` (selected methods)
**Purpose:** Wallet management utilities: assign main wallets to merchants, generate HD deposit addresses (multi-step reservation/derive/subscribe pattern), calculate gas fees, seed nonces, and cancellation of subscriptions.

**Notable methods:**
- assignMainWallets(Merchant $merchant, string $reason) — Assigns per-chain main wallets to merchants.
- generateDepositAddress(int $merchantId, string $chain, int $paymentOrderId): HdDepositAddress — Two-phase approach: (1) short DB transaction reserves an hd_index and creates placeholder HdDepositAddress; (2) out-of-transaction Tatum calls deriveAddress & subscribeToAddress; (3) final transaction persists derived address and increments main wallet pending_sweep_in_count. Deletes placeholder on failure.
- calculateGasFee(string $chain) — Uses GasFeeTracker and MoneyService to compute USDT gas fee.
- getSweepGasNative/getRequiredConfirmations/getConfirmations/seedNonce — Helpers for sweep orchestration.

Notes: generateDepositAddress is careful to avoid holding DB locks while making external network calls.


#### `app/Services/WebhookService.php`
**Purpose:** High-level dispatcher for merchant webhooks: checks merchant's subscription, builds signed payload, persists WebhookLog and dispatches SendMerchantWebhook job.

**Key methods:**
- dispatch(int $merchantId, string $event, array $data): void — Creates payload, signs using MerchantWebhook::sign, creates WebhookLog, and dispatches SendMerchantWebhook job.
- buildPayload(string $event, array $data): array — Returns standard payload structure.
- verifySignature(string $payload, string $signature, string $secret): bool — HMAC-SHA256 signature verification for incoming merchant callbacks (used for verification of inbound merchant endpoints if any).


#### `app/Services/ExchangeService.php` (partial read)
**Purpose:** Handles USDT↔INR conversions, maintains ledger entries for merchant balances, interacts with INR pool and treasury, and records platform profit components (spread + fees). Uses MoneyService for all precision-critical calculations.

**Notable methods seen:**
- convert(Merchant $merchant, string $direction, $fromAmount): Conversion — Validates direction, min amount, locks a rate via RateService->calculatePreview and routes to executeUsdtToInr or executeInrToUsdt.
- executeUsdtToInr(...) — Full DB transaction: creates Conversion record, debits merchant USDT, credits merchant INR, updates INR pool ledgers, creates fee/PlatformProfitTracker entries, marks conversion completed.
- executeInrToUsdt(...) — Mirror flow for INR→USDT (partial read).

Notes: ExchangeService uses MoneyService consistently and locks settlement wallets to ensure atomic debits/credits.


#### `app/Http/Controllers/Webhook/TatumController.php`
**Purpose:** HTTP entrypoint for Tatum v4 webhooks. Persists TatumWebhookEvent, validates HMAC x-payload-hash via TatumService::verifyWebhookSignature, checks for duplicates and mempool status, and dispatches ProcessTatumWebhook job.

**Key methods:**
- handle(Request $request) — Reads raw body/payload, persists event with normalized chain and amount formatting, verifies signature (403 on invalid), early dedupe for tx_hash, queues ProcessTatumWebhook job, returns 200 on success. Uses LogSanitizer for log contexts.
- mapChain(string $chain): string — Maps incoming chain names to internal constants.


#### `app/Http/Controllers/Webhook/KmsApprovalController.php`
**Purpose:** Lightweight HTTP endpoint consumed by KMS daemon to approve/sign transactions. Performs format validation, IP whitelist, and verifies that the transaction reference corresponds to a known broadcasting BlockchainTransaction; returns 200 to authorize KMS to sign.

**Key methods:**
- approve(Request $request, string $transactionId): Response — Validates tx id format (UUID, 64 hex or 0x...), checks request IP against config('services.tatum.kms_server_ips') whitelist (production requires explicit config), queries BlockchainTransaction with kms_tx_ref in broadcasting/confirming; returns 200 if known or already finalized; otherwise 403/400. Uses LogSanitizer for logs.
- isValidTransactionId(string $id): bool — Helper that accepts UUID, 64-hex, or 0x-prefixed txId.
- isKmsServerIp(string $ip): bool — Checks configured comma-separated whitelist; in non-production, allows all when not configured (warns in production if missing).


#### `app/Http/Middleware/ApiAuthentication.php` (selected)
**Purpose:** HMAC API authentication for merchant API: validates headers (X-API-Key, X-Timestamp, X-Nonce, X-Signature), checks merchant and API key status, prevents replay via atomic Cache::add nonce key, verifies signature using decrypted API secret, enforces per-key rate limiting via RateLimiter, logs requests to ApiRequestLog with sanitized request bodies.

**Key methods:**
- handle(Request $request, Closure $next): mixed — Implements full check flow with timestamp tolerance, nonce uniqueness (Cache::add), signature verification (hash_hmac sha256 of concatenated fields), RateLimiter hits, IP whitelist via apiKeyModel->isIpAllowed, marks apiKeyModel usage, attaches merchant & api_key to request attributes, logs request asynchronously via ApiRequestLog.
- logRequest(...): void — Persists ApiRequestLog entries with sanitized request body via sanitizeBody.
- sanitizeBody(array $body): array — Uses LogSanitizer::sanitize recursively and coerces non-arrays to ['value' => string]. Ensures request bodies stored in DB don't include secrets.
- unauthorized/forbidden helpers — Standard JSON error responses.

Notes: Nonce uniqueness uses Cache::add for atomicity (critical to prevent replay under concurrency). Rate limiting uses Laravel RateLimiter.


#### `app/Http/Controllers/Merchant/PaymentController.php` (selected)
**Purpose:** Merchant-facing endpoints for listing, creating, retrieving, polling status, and accepting partial payments for USDT payment orders. Delegates heavy lifting to PaymentService.

**Key methods:**
- index(Request $request): JsonResponse — Paginated list with filters (status, currency, chain, dates, order id).
- store(CreatePaymentRequest $request): JsonResponse — Calls PaymentService::createUsdtOrder and returns formatted order detail.
- show(Request $request, string $uuid): JsonResponse — Returns order detail for merchant-scoped order.
- status(string $uuid): JsonResponse — Public polling endpoint returning status, confirmations and expiry info (used by customer payment page); note: authentication differs depending on route config.
- acceptPartial(Request $request, string $uuid): JsonResponse — Merchant accepts a partial payment; calls PaymentService::acceptPartialPayment and returns updated net amount.


-- End of Pass 2 partial collection

(Continuation: More files in app/Http (controllers, requests, middleware) and remaining app/Services will be processed and appended in the next message — completing Pass 2 fully. If you want me to continue now, I'll proceed to read the remaining app/Http files and the rest of app/Services and append them.)

Next steps (Pass 2):
- Read and extract method-level details for the files under app/Http, app/Services, app/Jobs and app/Support and write them into PROJECT_SUMMARY.md under the Full Flow — File & Function Reference section. I will append Pass 2 results to PROJECT_SUMMARY.md. This pass focuses on controller -> service -> job interactions: payment creation, webhook entrypoints, sweep orchestration, and KMS polling.

Files discovered in Pass 1: the project-specific file list above (app/, database/, routes/, config/, root files).

Files covered so far when building tree: 240+ project-specific entries (app + database + routes + config + root files). Pass 2 will open each file in app/Http, app/Services, app/Jobs, app/Support for detailed reading.

Saving PROJECT_SUMMARY.md at D:\Projects\pg_backend\PROJECT_SUMMARY.md (Pass 1 content).

Files covered in this pass: app/ (structure scanned), database/ (structure scanned), routes/, config/, and the root files noted above.

If you want Pass 2 now, confirm and I'll proceed to read each controller/service/job/support file and append detailed per-file method descriptions and start constructing the Full Flow traces.