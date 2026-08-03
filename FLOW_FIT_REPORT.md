# cp_backend — Desired-Flow Fit Report

**Repository reviewed:** `asif-alisherani/cp_backend` (cloned 2 Aug 2026)  
**Method:** static architecture/code review of routes, models, migrations, services, jobs and tests. This is not a production penetration test, custody/legal review, or end-to-end test against Tatum/banking providers.

## Executive conclusion

The project is a substantial Laravel crypto gateway foundation. It already models the important actors (USDT/INR merchant type, HD addresses, main wallets, gas wallets, treasury wallets, ledgers, conversions, KMS/Tatum transaction lifecycle) and it has meaningful implementation for **USDT pay-in**, native-coin pay-in (BNB/TRX/ETH), sweeps, USDT payout, USDT/INR conversion accounting, and treasury USDT withdrawal.

It is **not yet ready to represent the requested final product**. The largest blockers are:

1. **INR gateway is not implemented end-to-end.** INR payment creation is accepted by validation but enters the stablecoin order path, which requires a blockchain `chain`; this makes INR pay-in internally inconsistent/broken.
2. **Native-coin payout is missing.** BNB/TRX/ETH can be accepted and credited, but merchant withdrawal accepts only `USDT` or `INR`, and the payout processor only broadcasts USDT.
3. **Merchant conversion deposits are missing as a dedicated workflow.** There is no conversion-deposit intent/address/receipt/reconciliation flow. Conversion only consumes a settlement-wallet balance.
4. **INR→crypto conversion only changes database balances.** It debits a treasury cached USDT balance, but does not create/broadcast the required treasury-to-merchant crypto transfer. The same concern applies to INR→BNB/TRX/ETH.
5. **Your requirement is chain-specific USDT, but the balance/ledger model uses one `USDT` balance.** ERC20-USDT, BEP20-USDT and TRC20-USDT are not separately owned/accounted for at the merchant-settlement level.

**Release recommendation:** do not go live with custody/payment functionality until the P0 items below are addressed and reconciliation, idempotency and adversarial test coverage are expanded.

---

## 1. Requested flow vs current implementation

Legend: **Implemented** = the main lifecycle exists; **Partial** = foundation exists but material flow mismatch remains; **Missing** = not implemented.

| Desired capability | Status | Evidence / finding |
|---|---|---|
| One merchant is either USDT or INR | **Implemented** | `merchants.account_type`, `Merchant::isUsdt()/isInr()`, registration validation, and API payment validation enforce the account types. INR readiness additionally requires KYC. |
| USDT merchant: USDT on ERC20/BEP20/TRC20 pay-in | **Implemented** | `CreatePaymentRequest`, `PaymentService::createStablecoinOrder`, HD-address generation, Tatum webhooks and sweep jobs cover this core flow. |
| USDT merchant: BNB / TRX / ETH pay-in | **Partial** | Native orders, address subscriptions, confirmations, and sweep logic exist. However the downstream withdrawal path is absent, so settlement cannot complete as requested. |
| Customer pays amount + 5× gas fee for USDT | **Implemented (configurable)** | `WalletService::calculateGasFee()` uses `gas_fee_multiplier`, default 5. The payment-order response shows order amount + calculated fee. Validate the fee quote/reconciliation with real chain conditions. |
| Per-payment HD deposit address, one HD master per chain | **Implemented** | `hd_wallet_master_keys` is unique per BEP20/TRC20/ERC20; `PaymentService` creates an address per payment. |
| Multiple main wallets per chain; merchant assigned wallet; sharing allowed | **Implemented** | `main_wallets` supports multiple records and capacity; `merchant_main_wallet_assignments` assigns one active wallet per merchant/chain. |
| Sweep deposit address to assigned main wallet; gas wallet funds token sweep | **Implemented / Partial** | `SweepService` sends gas to USDT deposit addresses then sweeps token to the assigned main wallet. Native flow keeps a reserve rather than using the gas wallet, which is sensible for native assets. Must be live-chain tested. |
| Main wallet → merchant external wallet for every supported asset | **Partial** | Implemented only for **USDT**. `WithdrawalRequest` allows only USDT/INR; `PayoutService::processPayout()` processes only USDT. No BNB/TRX/ETH payout implementation. |
| Fees/platform fees → treasury | **Partial** | Fee-sweep and treasury ledger models/services exist. Check native-coin fee collection/reconciliation explicitly: fee sweep service is predominantly USDT-oriented. |
| USDT/BNB/TRX/ETH → INR conversion, accounting only | **Partial** | `ExchangeService` implements these directions with settlement-wallet debit and INR-pool credit. It does not itself prove that converted crypto is swept from the relevant main wallet to the appropriate treasury wallet. It should create an explicit, idempotent treasury-sweep obligation and reconcile the chain transaction. |
| USDT merchant self-deposits crypto, then converts to INR | **Missing** | No merchant “conversion deposit” intent/address endpoint, address ownership/type, webhook matcher, or conversion-deposit reconciliation exists. Existing payment orders are customer pay-ins and require order data. |
| INR merchant INR pay-in and INR pay-out | **Missing / currently inconsistent** | API validation permits INR only for INR merchants, but `PaymentService::createUsdtOrder()` calls `createStablecoinOrder()`, which reads `$data['chain']` and creates a USDT order. INR has no provider intent, webhook, confirmation/reconciliation, settlement credit, or payout-provider implementation. |
| INR merchant INR → USDT/BNB/TRX/ETH, then manually withdraw crypto from treasury | **Partial and unsafe as a final flow** | Exchange directions and balance columns exist. `inr_to_usdt` reduces `TreasuryWallet.cached_usdt_balance` and credits merchant USDT balance, but does not reserve/broadcast a treasury transfer. Native directions have equivalent accounting-only behaviour. The later merchant payout path is from the merchant's assigned **main wallet**, not treasury, contradicting your desired treasury source. |
| INR merchant crypto deposit → INR conversion | **Missing** | Same missing conversion-deposit workflow. Also INR merchants are prevented from creating crypto payment orders, as desired for gateway pay-in, so a distinct deposit flow is necessary. |
| Admin treasury → private external wallet | **Implemented for USDT only** | `POST /admin/wallets/treasury/withdraw` does 2FA, KMS transaction creation and audit records. It accepts USDT only; native-asset treasury withdrawals are absent. |

---

## 2. Important architecture mismatch: currency versus asset/chain

Your design treats these as distinct assets:

- `USDT:ERC20`
- `USDT:BEP20`
- `USDT:TRC20`
- `ETH:ERC20`, `BNB:BEP20`, `TRX:TRC20`
- `INR`

The current settlement-wallet columns collapse all USDT into `usdt_available/pending/locked`. A payout accepts a chosen chain, but its available balance does not demonstrate that the assigned main wallet on that chain actually holds the USDT. This can allow a merchant to receive USDT on one chain and request payout on another, relying on accidental platform liquidity.

### Recommended correction

Use an **asset key** everywhere that determines custody or settlement:

```
USDT:ERC20 | USDT:BEP20 | USDT:TRC20 | ETH:ERC20 | BNB:BEP20 | TRX:TRC20 | INR
```

Either:

- replace wide balance columns with an append-only `merchant_asset_balances` / `merchant_ledger_accounts` table keyed by `(merchant_id, asset_key)`, or
- retain summary columns only for display and make the immutable double-entry ledger authoritative.

Every payment, sweep, conversion, payout, reversal and admin adjustment must have an idempotency key and balanced ledger entries. Do not use a mutable cached on-chain balance as the financial source of truth.

---

## 3. P0 blockers (fix before any real funds)

### P0-1 — Build a separate INR payment gateway lifecycle

**Observed:** `CreatePaymentRequest` permits INR for INR merchants, but `PaymentService::createUsdtOrder()` routes all non-native currencies into `createStablecoinOrder()`. That method uses a chain, USDT fee configuration, USDT service type and an HD blockchain deposit address.

**Required design:**

1. `POST /api/v1/payments` branches by account type/asset:
   - USDT merchant: existing on-chain order flow.
   - INR merchant: `InrPaymentIntent`/`PaymentOrder(service_type=inr_gateway)` with INR amount, provider, provider payment reference, expiry and callback URL.
2. Create payment/collect request through the chosen INR provider.
3. Verify provider webhook signature and persist the raw event idempotently.
4. Reconcile webhook/reference/amount/status, then credit `INR` settlement balance only once.
5. Implement INR payout as a separate provider payout state machine (beneficiary verification, initiation, provider callback/polling, retry/reversal/reconciliation).
6. Gate INR product capabilities behind KYC and provider risk/limits.

Do not reuse an HD address or a blockchain `chain` for INR.

### P0-2 — Implement or disable native-coin payout

**Observed:** native pay-ins credit BNB/TRX/ETH balance fields, but `WithdrawalRequest` allows only USDT/INR and `PayoutService` has no native processing.

**Required:** either disable BNB/TRX/ETH payment creation now, or add native withdrawals with:

- per-currency validation and decimals;
- exact chain mapping (BNB→BEP20, TRX→TRC20, ETH→ERC20);
- source main-wallet reservation and balance checks;
- chain-specific transaction builders/KMS signing/nonces;
- gas policy (deduct in asset or platform-funded; never silently assume);
- confirmed/reversed state transitions and ledger entries.

### P0-3 — Build conversion-deposit intents

A merchant needs a controlled way to deposit crypto **for conversion**, not by pretending to be a customer payment.

Introduce a `conversion_deposits` table / state machine:

```
created → awaiting_payment → detected → confirming → swept_to_treasury
→ credited_for_conversion → converted | expired | failed | manual_review
```

It should record merchant, asset key, HD address, chain, expected amount, received amount, chain transaction hash, sweep transaction hash, conversion id and idempotency key. Generate an HD address tied to this intent, subscribe correctly, validate the token/chain, and sweep directly to the treasury (or main then a separately recorded treasury sweep). Only execute the INR ledger credit/conversion after the required chain condition is met.

### P0-4 — Make INR→crypto physically settle from treasury

For INR→crypto, a DB credit is not the delivery of crypto. Create a conversion order that:

1. locks merchant INR;
2. locks/reserves the specific treasury asset on the intended chain;
3. fixes quote/rate/expiry and fees;
4. broadcasts treasury → merchant withdrawal address using KMS;
5. waits for required confirmations;
6. completes or reverses both sides through ledger entries.

If you intentionally want a “conversion balance then manual withdrawal” product, label it as such and make the manual withdrawal source **treasury** for conversion-derived crypto, not the merchant-assigned main wallet. Maintain a clear source/reservation record to avoid double-spending.

### P0-5 — Rework authorization boundaries by account type and flow

The API payment endpoint has account-type validation, but exchange and withdrawal endpoints need explicit policy checks. Enforce a capability matrix server-side, not only in UI:

- USDT account: on-chain pay-in, same-asset payout, crypto→INR conversion, crypto conversion deposit.
- INR account: INR pay-in/out, INR→crypto conversion + treasury-sourced crypto withdrawal, crypto conversion deposit.
- no cross-product gateway payments.

---

## 4. P1 correctness and operational work

1. **Payout source consistency.** The desired normal USDT payout source is the assigned main wallet. Preserve that. Conversion-originated crypto from INR needs treasury ownership/reservation and a different source or an explicit treasury→main transfer first.
2. **Fee ownership.** Write down whether customer-paid 5× gas is: (a) a fixed service fee, (b) refundable unused gas, or (c) actual gas reimbursement. The current accounting must separately record quoted fee, actual gas, remainder/profit and chain transaction. Native assets need an equivalent policy.
3. **Treasury asset support.** Current treasury model/API is USDT-oriented. Add native-asset balances and withdrawal support if the treasury will retain BNB/TRX/ETH conversion assets/fees.
4. **Provider reconciliation.** Add scheduled reconciliation for every chain and INR provider: compare provider/on-chain transactions, wallet balances, internal transactions, ledger totals and unresolved events. Alert and stop payouts on material variance.
5. **Address controls.** Existing merchant withdrawals use verified saved addresses and 2FA. Your phrase “enter wallet address and click withdraw” should still require address validation, confirmation/cooldown, risk rules, whitelist and strong 2FA. Do not permit arbitrary immediate destination changes for a custody product.
6. **Rate locking.** Use quote IDs, expiry, rate source timestamp, spread/fee snapshot and atomic liquidity reservation. Never recompute a user-confirmed conversion with a later rate.
7. **Risk/limits.** Add per-asset, per-chain, daily, beneficiary, KYC tier, velocity and manual-review controls. Make admin treasury withdrawal multi-approval for production, rather than a single administrator + TOTP.
8. **Failure/recovery.** Define exactly how to handle underpayment, overpayment, wrong token to correct address, wrong chain, late payment, sweep failure after customer confirmation, blockchain reorg, provider callback delay, and duplicate webhooks.

---

## 5. Good foundations already present

- Two merchant types and INR KYC readiness model.
- HD master key table and per-payment deposit address approach.
- Main wallet assignment abstraction, including multiple wallets/capacity.
- Separate chain treasury and gas wallet concepts.
- Tatum webhook persistence, signature verification/KMS approval components, confirmation jobs and sweep jobs.
- Merchant settlement wallet and ledger concepts; conversion, fee and treasury ledger models.
- USDT payout flow with address verification, 2FA and KMS transaction lifecycle.
- Admin treasury withdrawal endpoint with a second 2FA verification and audit logging.
- Native-coin model/migration groundwork and native pay-in implementation.

These should be retained, but the accounting model should become asset/chain-aware before extending the product.

---

## 6. Test and documentation assessment

Only a small test suite is present: API rate limiting, duplicate/signature webhook tests, KMS lifecycle, payment status, Tatum webhook dispatch and a few unit tests. There are no visible end-to-end tests for:

- USD/INR or INR-provider lifecycle;
- conversion accounting and rollback;
- USDT/native sweeps through confirmation;
- USDT/native payout confirmation/reversal;
- treasury withdrawal lifecycle;
- asset/chain isolation;
- concurrent deposits/payouts/conversions;
- reconciliation discrepancies.

The repository `README.md` is still the default Laravel README. Replace it with setup instructions, environment variables/secrets handling, wallet/KMS deployment, webhook contracts, queue/scheduler requirements, API docs, state diagrams, operational runbooks, and a clear test/deployment guide.

---

## 7. Suggested delivery order

1. Freeze scope: decide whether native coins are actually launch assets and whether conversion results are immediately sent or stored for manual withdrawal.
2. Implement asset-keyed accounting and immutable double-entry ledger/reconciliation backbone.
3. Complete USDT-only launch path end-to-end: pay-in → confirmation → sweep → main wallet → USDT same-chain payout → fee sweep → treasury admin withdrawal.
4. Either complete native-coin payouts or disable native pay-ins.
5. Add conversion-deposit intents and crypto→INR conversion reconciliation.
6. Build INR provider adapter, INR pay-in, INR payout, callback verification and reconciliation.
7. Build INR→crypto treasury-reserve + on-chain delivery/manual treasury withdrawal flow.
8. Add integration tests with provider/Tatum fakes, concurrency tests, failure/recovery tests, observability and operational controls.
9. Commission an independent security, smart/custody architecture and regulatory/compliance review before launch.

---

## Key code locations reviewed

- Merchant type enforcement: `app/Models/Merchant.php`, `app/Http/Requests/Merchant/RegisterRequest.php`, `app/Http/Requests/Api/CreatePaymentRequest.php`
- Payment and native pay-in: `app/Services/PaymentService.php`, `app/Jobs/ProcessTatumWebhook.php`, `app/Services/SweepService.php`
- Wallet topology: `database/migrations/2024_01_01_000008_create_blockchain_wallets_table.php`, `app/Services/WalletService.php`
- Withdrawals: `app/Http/Requests/Merchant/WithdrawalRequest.php`, `app/Http/Controllers/Merchant/PayoutController.php`, `app/Services/PayoutService.php`
- Conversion/rates: `app/Http/Controllers/Merchant/ExchangeController.php`, `app/Services/ExchangeService.php`, `app/Services/RateService.php`
- Treasury admin withdrawal: `app/Http/Controllers/Admin/WalletController.php`, `app/Services/TreasuryService.php`
- Current test coverage: `tests/Feature/`, `tests/Unit/`
