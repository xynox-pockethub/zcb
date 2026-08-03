# Full Project Intended Flow & Remaining Implementation Work

## 1. Product Rules

### Merchant account types

Each merchant has one gateway account type:

- **USDT account** — customer gateway pay-ins are crypto only.
- **INR account** — customer gateway pay-ins are INR only.

Both account types may use the exchange wallet to deposit, hold, convert, and withdraw INR and supported crypto assets.

### Supported custody assets

All custody/accounting must be keyed by exact asset and chain:

```text
USDT:ERC20
USDT:BEP20
USDT:TRC20
ETH:ERC20
BNB:BEP20
TRX:TRC20
INR
```

`USDT:ERC20`, `USDT:BEP20`, and `USDT:TRC20` are different assets for settlement and payout purposes. No cross-chain payout is allowed without a separately recorded platform conversion/rebalancing operation.

---

## 2. Wallet Topology

For each supported chain (ERC20, BEP20, TRC20):

1. One HD-wallet master key / xpub for generating unique deposit addresses.
2. Multiple merchant-assigned main wallets per chain.
3. One treasury wallet per chain.
4. One gas wallet per chain.

### Main-wallet rule

Merchant gateway crypto funds use:

```text
Customer deposit HD address → merchant assigned main wallet
```

A main wallet can be assigned to multiple merchants. A merchant uses its assigned wallet for ordinary crypto gateway pay-in settlement and same-chain crypto payout.

### Treasury rule

Platform fees and conversion deposits use:

```text
Conversion deposit HD address → matching chain treasury wallet
```

Treasury holds platform crypto inventory, conversion crypto, platform fees, and liquidity used for INR→crypto conversions.

---

## 3. Gateway Pay-in Flows

### 3.1 USDT-account merchant crypto gateway

Supported customer pay-ins:

```text
USDT ERC20
USDT BEP20
USDT TRC20
ETH ERC20
BNB BEP20
TRX TRC20
```

Flow:

```text
Merchant API creates payment order
→ platform creates unique HD deposit address for exact asset/chain
→ Tatum subscription/webhook detects payment
→ platform verifies signature, address, asset, chain, USDT contract, amount
→ platform waits required confirmations
→ settlement/fee accounting occurs
→ HD address is swept to assigned main wallet
→ merchant receives exact asset-key settlement balance
→ merchant manually requests same-asset/same-chain withdrawal
→ main wallet sends crypto to verified merchant address
```

For USDT token sweeps, gas comes from the matching gas wallet. Customer charge includes the configured gas-fee policy (currently intended as 5× estimated gas).

### 3.2 INR-account merchant INR gateway

Indpay Deep Link flow:

```text
Merchant API creates INR payment
→ platform creates internal INR payment order
→ backend privately calls Indpay payin_intent_link.php
→ platform returns UPI URI and QR data to checkout page
→ payer completes UPI payment
→ Indpay callback/polling triggers status lookup
→ platform verifies provider order ID, SUCCESS status, amount, unique UTR
→ platform credits INR settlement balance exactly once
```

Indpay callback data is never trusted as final settlement. Provider status API is authoritative.

---

## 4. Merchant Exchange Deposit Flows

### 4.1 Merchant INR deposit for exchange

Available to both account types.

```text
Merchant creates INR exchange-deposit intent
→ platform creates Indpay UPI Deep Link
→ merchant pays through UPI
→ Indpay status verification
→ platform credits merchant INR exchange/settlement balance
→ merchant may convert INR to selected crypto asset/chain
```

### 4.2 Merchant crypto deposit for exchange

Available to both account types.

```text
Merchant chooses crypto asset + chain
→ platform creates conversion-deposit intent
→ platform allocates HD address for selected chain
→ merchant sends crypto to HD address
→ Tatum webhook + confirmations validate deposit
→ HD address is swept to matching treasury wallet
→ treasury sweep is confirmed
→ platform creates treasury and asset-ledger records
→ crypto → INR conversion executes
→ merchant INR balance is credited
```

A crypto conversion deposit must never use the ordinary gateway sweep destination. It must go to treasury.

---

## 5. Exchange Flows

### 5.1 Crypto → INR

Available to both account types:

```text
USDT:ERC20/BEP20/TRC20 → INR
ETH:ERC20 → INR
BNB:BEP20 → INR
TRX:TRC20 → INR
```

Two sources are possible:

1. Existing asset-key merchant settlement balance.
2. Confirmed merchant crypto conversion-deposit intent swept to treasury.

Required behavior:

```text
Lock/debit exact merchant crypto asset
→ record locked quote, rate, spread, fee, and idempotency key
→ record/ensure treasury receipt or ownership
→ debit INR pool/platform INR liquidity
→ credit merchant INR asset balance
→ record conversion, treasury ledger, asset ledger, fee ledger
```

### 5.2 INR → crypto

Available to both account types:

```text
INR → USDT:ERC20/BEP20/TRC20
INR → ETH:ERC20
INR → BNB:BEP20
INR → TRX:TRC20
```

Required behavior:

```text
Merchant requests quote and selects asset + chain
→ platform locks INR balance
→ platform reserves matching treasury asset/chain liquidity
→ conversion creates merchant crypto asset entitlement
→ merchant manually requests crypto withdrawal to verified address
→ treasury wallet sends selected asset/chain
→ KMS + chain confirmation
→ payout completes, or all locked balances/reservations reverse
```

No auto blockchain selection. Merchant explicitly selects asset and chain.

---

## 6. Payout Flows

### 6.1 Crypto payouts

Gateway-originated crypto payout:

```text
Merchant asset-key balance
→ lock balance
→ use merchant assigned main wallet for matching chain
→ KMS-signed transfer to verified withdrawal address
→ chain confirmation
→ complete or reverse
```

Conversion-originated INR→crypto payout:

```text
Treasury-reserved asset-key balance
→ KMS-signed treasury transfer to verified merchant address
→ chain confirmation
→ complete or reverse
```

Native payouts still need full implementation for BNB, TRX, and ETH.

### 6.2 INR payouts

```text
Merchant INR balance
→ merchant selects verified bank account
→ lock INR balance
→ backend calls Indpay payout API
→ Indpay payout status verification
→ SUCCESS + matching amount + UTR: complete
→ FAILED: reverse locked INR to available INR
```

---

## 7. Admin Treasury Flow

Admin can view treasury asset balances and transaction history.

```text
Admin selects asset/chain
→ enters verified/private destination wallet
→ enters amount and description
→ second-factor confirmation
→ treasury asset is reserved
→ KMS approval validates recorded operation
→ transaction broadcasts and confirms
→ treasury ledger/audit record completes
```

Production should use multi-approval and strict destination allowlisting for high-risk treasury withdrawals.

---

## 8. Tatum Integration Policy

### Confirmed/current usage

```text
HD address: GET /v3/{chain}/address/{xpub}/{index}
Subscriptions: POST /v4/subscription
Portfolio: GET /v4/data/wallet/portfolio?addresses=...
EVM token transfer: POST /v3/blockchain/token/transaction
TRC20 transfer: POST /v3/tron/trc20/transaction
EVM native transfer: POST /v3/{ethereum|bsc}/transaction
TRX transfer: POST /v3/tron/transaction
KMS status: GET /v3/kms/{id}
EVM tx lookup: GET /v4/data/transactions/hash?hashes=...
```

### Webhook policy

```text
HMAC-SHA512 verification using x-payload-hash
hash_equals comparison
persist event before async processing
idempotency by transaction hash/event data
legacy template default until enriched payloads are captured in sandbox
unknown payload/asset/contract/chain → manual review
```

### KMS policy

KMS approval must validate:

```text
known internal transaction
operation status is signable
expected chain and asset
expected source address
expected destination address
expected amount
matching treasury/main-wallet reservation
not expired / not already signed
```

---

## 9. Existing Foundation Already Added

- Indpay configuration, Deep Link request, status verification, balance lookup.
- Indpay INR payout initiation/status polling foundation.
- Indpay callback event persistence.
- INR exchange-deposit endpoint foundation.
- Asset-key balance and asset-ledger migrations/models/services.
- Conversion-deposit intent migration/model/service/controller foundation.
- Conversion treasury destination resolver.
- Tatum HMAC-SHA512 correction.
- Tatum portfolio `addresses` correction.
- Tatum transaction lookup `hashes` correction.
- Tatum webhook chain normalization and legacy/enriched parser support.
- SQLite test migration compatibility changes for existing MySQL-only migrations.

---

## 10. Remaining Implementation Work

### P0 — Required before funds or production

1. **Conversion-deposit HD address allocation**
   - Current `hd_deposit_addresses` links to `payment_orders` only.
   - Add a safe relationship/routing mechanism for conversion deposit intents.
   - Allocate HD index atomically and store intent/address mapping.

2. **Conversion-specific webhook and confirmation branch**
   - Detect whether a Tatum event belongs to gateway payment or conversion intent.
   - Validate exact asset, chain, USDT contract, recipient, and amount.
   - Do not create normal merchant gateway settlement credit for conversion deposits.

3. **HD → treasury sweep module**
   - Create a separate conversion sweep job and resolver.
   - Do not reuse `SweepHdToMain` destination behavior.
   - USDT: gas wallet funds HD address, then HD token sweep goes to treasury.
   - Native: reserve chain fee and sweep remainder to treasury.
   - Track KMS reference, tx hash, confirmations, failures, retries.

4. **Treasury receipt and conversion settlement**
   - Create treasury ledger and asset-ledger entries only after confirmed sweep.
   - Execute crypto→INR conversion atomically/idempotently.
   - Unknown/failure states go to manual review.

5. **INR → crypto treasury payout module**
   - Treasury asset reservations per asset/chain.
   - Treasury-sourced KMS transfer.
   - Confirmation/reversal workflow.

6. **BNB/TRX/ETH payout implementation**
   - Validation, correct decimals, nonce handling, gas/fee handling, signing, confirmation, reversal.

7. **Migrate existing flows to asset-key ledger**
   - Gateway payments, conversion, payout, reversal, fee, dashboard balances.
   - Keep old wide settlement columns only as transitional display caches until migration is complete.

### P1 — Operational/security completion

8. Treasury multi-asset balance/reservation table and reconciliation.
9. KMS approval strict validation against internal operation records.
10. Exact USDT contract validation for every chain.
11. Tatum KMS completed/failed event handling or polling fallback.
12. Tatum reorg/dropped transaction state handling.
13. Admin manual-review queue, retry controls, reconciliation alerts.
14. Rate quote IDs, expiry, fee/spread snapshots, and liquidity reservation.
15. Bank-account and withdrawal-address risk controls, cooldown, limits, 2FA.

### P2 — API/UI/reporting

16. Merchant conversion deposit history/status/address endpoints.
17. Asset-key balance API/dashboard display.
18. Conversion quote/history/details endpoints.
19. Treasury asset dashboard and reservation visibility.
20. Admin audit/reporting/export endpoints.
21. Provider-neutral merchant-facing response formats and webhook contracts.

---

## 11. Required Test Matrix

Before production, test at minimum:

```text
USDT ERC20/BEP20/TRC20 pay-in and same-chain payout
ETH/BNB/TRX pay-in and payout
Indpay pay-in and payout success/pending/failed
Duplicate Indpay callback and duplicate UTR
Tatum HMAC-SHA512 invalid/valid payload
Wrong USDT contract / wrong token / wrong chain
Legacy and enriched Tatum webhook payloads
Underpayment, overpayment, expired payment, late payment
Conversion deposit confirmation and treasury sweep
Sweep failure, gas funding failure, KMS signing failure
TRC20 insufficient energy/bandwidth
EVM nonce collision / dropped transaction / replacement handling
INR→crypto insufficient treasury liquidity
Treasury payout confirmation and reversal
Concurrent withdrawal/conversion requests
Tatum reorg/manual-review behavior
Admin treasury withdrawal and audit trail
```

---

## 12. Production Constraints

```text
Do not use real funds before sandbox tests and independent audit.
Never expose API keys, mnemonics, private keys, KMS wallet.dat, or transaction PINs.
Use Tatum KMS with four-eye approval in production.
Use provider status APIs as authoritative for Indpay settlement.
Unknown provider or chain state must never auto-credit a merchant.
```
