<?php
// app/Http/Controllers/Admin/WalletController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BlockchainTransaction;
use App\Models\GasWallet;
use App\Models\InrPool;
use App\Models\InrPoolLedger;
use App\Models\MainWallet;
use App\Models\SystemSetting;
use App\Models\TreasuryLedger;
use App\Models\TreasuryWallet;
use App\Services\MoneyService;
use App\Services\TreasuryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WalletController extends Controller
{
    // ─── Wallet Overview ──────────────────────────────────────

    public function overview(Request $request): JsonResponse
    {
        $mainWallets = MainWallet::where('status', 'active')->get();
        $treasury    = TreasuryWallet::all();
        $gas         = GasWallet::all();
        $inrPool     = InrPool::first();

        return response()->json([
            'success' => true,
            'data'    => [
                'main_wallets_total_usdt' => MoneyService::formatToDecimals(
                    $mainWallets->reduce(
                        fn($c, $w) => MoneyService::add($c, $w->cached_usdt_balance, 6), '0'
                    ), 6
                ),
                'treasury_total_usdt' => MoneyService::formatToDecimals(
                    $treasury->reduce(
                        fn($c, $w) => MoneyService::add($c, $w->cached_usdt_balance, 6), '0'
                    ), 6
                ),
                'inr_pool_available' => MoneyService::formatToDecimals(
                    $inrPool->available_balance ?? '0', 2
                ),
                'alerts' => [
                    'low_treasury' => $treasury->filter(fn($w) => $w->isBalanceLow())
                        ->pluck('chain')->toArray(),
                    'low_gas'      => $gas->filter(fn($w) => $w->isBalanceLow())
                        ->pluck('chain')->toArray(),
                    'low_inr_pool' => $inrPool?->isLow() ?? false,
                ],
            ],
        ]);
    }

    // ─── Main Wallets ─────────────────────────────────────────

    public function mainWallets(Request $request): JsonResponse
    {
        $wallets = MainWallet::orderBy('chain')->orderBy('label')->get();

        return response()->json([
            'success' => true,
            'data'    => $wallets->map(fn($w) => [
                'id'                      => $w->id,
                'label'                   => $w->label,
                'chain'                   => $w->chain,
                'address'                 => $w->address,
                'status'                  => $w->status,
                'assigned_merchant_count' => $w->assigned_merchant_count,
                'max_capacity'            => $w->max_merchant_capacity,
                'pending_sweep_in'        => $w->pending_sweep_in_count,
                'pending_payout'          => $w->pending_payout_count,
                'cached_usdt_balance'     => MoneyService::formatToDecimals($w->cached_usdt_balance, 6),
                'cached_native_balance'   => MoneyService::formatToDecimals($w->cached_native_balance, 8),
                'balance_updated_at'      => $w->balance_updated_at,
                'is_native_low'           => $w->isNativeBalanceLow(),
                'unswept_fees'            => $w->getUnsweptFeesAmount(),
            ]),
        ]);
    }

    // ─── Treasury Wallets ─────────────────────────────────────

    public function treasuryWallets(Request $request): JsonResponse
    {
        $wallets = TreasuryWallet::all();

        return response()->json([
            'success' => true,
            'data'    => $wallets->map(fn($w) => [
                'id'                  => $w->id,
                'label'               => $w->label,
                'chain'               => $w->chain,
                'address'             => $w->address,
                'cached_usdt_balance' => MoneyService::formatToDecimals($w->cached_usdt_balance, 6),
                'low_balance_alert'   => MoneyService::formatToDecimals($w->low_balance_alert_usdt, 6),
                'is_low'              => $w->isBalanceLow(),
                'balance_updated_at'  => $w->balance_updated_at,
            ]),
        ]);
    }

    // ─── Treasury Balance with Live On-Chain Check ────────────

    /**
     * GET /admin/wallets/treasury/balance
     * Fetches live on-chain balance and compares with cached.
     */
    public function treasuryLiveBalance(Request $request): JsonResponse
    {
        $summary = app(TreasuryService::class)->getTreasurySummary();

        return response()->json([
            'success' => true,
            'data'    => $summary,
        ]);
    }

    // ─── Treasury Withdrawal History ──────────────────────────

    /**
     * GET /admin/wallets/treasury/withdrawals
     */
    public function treasuryWithdrawalHistory(Request $request): JsonResponse
    {
        $request->validate([
            'chain'    => ['sometimes', 'in:BEP20,TRC20,ERC20'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $history = app(TreasuryService::class)->getWithdrawalHistory(
            chain:   $request->chain,
            perPage: $request->input('per_page', 20)
        );

        return response()->json([
            'success' => true,
            'data'    => [
                'withdrawals' => $history->map(fn($l) => [
                    'id'             => $l->id,
                    'chain'          => $l->chain,
                    'amount'         => MoneyService::formatToDecimals($l->amount, 6),
                    'balance_before' => MoneyService::formatToDecimals($l->balance_before, 6),
                    'balance_after'  => MoneyService::formatToDecimals($l->balance_after, 6),
                    'tx_hash'        => $l->tx_hash,
                    'description'    => $l->description,
                    'created_by'     => $l->created_by,
                    'created_at'     => $l->created_at,
                ]),
                'pagination' => [
                    'total'        => $history->total(),
                    'per_page'     => $history->perPage(),
                    'current_page' => $history->currentPage(),
                    'last_page'    => $history->lastPage(),
                ],
            ],
        ]);
    }

    // ─── FEATURE 1: Withdraw from Treasury to External ────────

    /**
     * POST /admin/wallets/treasury/withdraw
     *
     * Admin-initiated on-chain USDT withdrawal from treasury
     * to an external private wallet.
     *
     * Security:
     * - Admin session + 2FA (admin.auth middleware)
     * - Additional 2FA verification IN this method
     * - IP + session already validated by AdminAuthentication
     * - All admin alerts sent
     * - Full audit trail in treasury_ledger + blockchain_transactions
     *
     * Request:
     * {
     *   "chain":       "TRC20",
     *   "to_address":  "TXxxxxxxxxx",
     *   "amount":      "5000",
     *   "description": "Monthly cold wallet transfer",
     *   "two_fa_code": "123456"
     * }
     */
    public function withdrawFromTreasury(Request $request): JsonResponse
    {
        $request->validate([
            'chain'       => ['required', 'in:BEP20,TRC20,ERC20'],
            'to_address'  => ['required', 'string', 'max:100'],
            'amount'      => ['required', 'numeric', 'gt:0'],
            'description' => ['required', 'string', 'max:500'],
            'two_fa_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $admin = $request->attributes->get('admin');

        // ── Additional 2FA check (even though admin panel requires 2FA login)
        //    This is a SECOND confirmation for high-risk on-chain action
        $failKey = "admin_2fa_fails:{$admin->id}";
        $fails   = Cache::get($failKey, 0);

        if ($fails >= 5) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => '2FA_LOCKED',
                    'message' => 'Too many failed 2FA attempts. Try again in 15 minutes.',
                ],
            ], 429);
        }

        $google2fa = new \PragmaRX\Google2FA\Google2FA();
        $secret    = $admin->getTwoFaSecret();

        if (!$secret || !$google2fa->verifyKey($secret, $request->two_fa_code, 1)) {
            Cache::put($failKey, $fails + 1, now()->addMinutes(15));

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_2FA',
                    'message' => 'Invalid 2FA code',
                ],
            ], 422);
        }

        Cache::forget($failKey);

        // ── Format amount
        $amountStr = MoneyService::formatToDecimals((string) $request->amount, 6);

        // ── Minimum withdrawal check (prevent dust amounts)
        if (MoneyService::compare($amountStr, '1.000000', 6) < 0) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'BELOW_MINIMUM',
                    'message' => 'Minimum treasury withdrawal is 1 USDT',
                ],
            ], 422);
        }

        try {
            $result = app(TreasuryService::class)->withdrawToExternal(
                chain:       $request->chain,
                toAddress:   $request->to_address,
                amount:      $amountStr,
                description: $request->description,
                adminId:     $admin->id
            );

            // Audit log
            $admin->log('treasury_external_withdrawal', [
                'entity_type' => 'treasury_wallet',
                'new_values'  => [
                    'chain'      => $request->chain,
                    'amount'     => $amountStr,
                    'to_address' => $request->to_address,
                    'tx_ref'     => $result['tx_ref'],
                    'description'=> $request->description,
                ],
            ]);

            return response()->json([
                'success' => true,
                'message' => "Treasury withdrawal of {$amountStr} USDT initiated on {$request->chain}",
                'data'    => $result,
            ]);

        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $e->getMessage(),
                ],
            ], 422);

        } catch (\RuntimeException $e) {
            Log::error('Treasury withdrawal failed', [
                'chain'    => $request->chain,
                'amount'   => $amountStr,
                'admin_id' => $admin->id,
                'error'    => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'WITHDRAWAL_FAILED',
                    'message' => 'Withdrawal failed: ' . $e->getMessage(),
                ],
            ], 500);
        }
    }

    // ─── Gas Wallets ──────────────────────────────────────────

    public function gasWallets(Request $request): JsonResponse
    {
        $wallets = GasWallet::all();

        return response()->json([
            'success' => true,
            'data'    => $wallets->map(fn($w) => [
                'id'                    => $w->id,
                'chain'                 => $w->chain,
                'native_token'          => $w->native_token,
                'address'               => $w->address,
                'cached_native_balance' => MoneyService::formatToDecimals($w->cached_native_balance, 8),
                'low_balance_threshold' => MoneyService::formatToDecimals($w->low_balance_alert_threshold, 8),
                'is_low'                => $w->isBalanceLow(),
                'balance_updated_at'    => $w->balance_updated_at,
            ]),
        ]);
    }

    // ─── INR Pool ─────────────────────────────────────────────

    public function inrPool(Request $request): JsonResponse
    {
        $pool   = InrPool::first();
        $ledger = InrPoolLedger::orderByDesc('created_at')->limit(20)->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'pool' => [
                    'available'         => MoneyService::formatToDecimals($pool->available_balance ?? '0', 2),
                    'reserved'          => MoneyService::formatToDecimals($pool->reserved_balance ?? '0', 2),
                    'total_credited'    => MoneyService::formatToDecimals($pool->total_credited ?? '0', 2),
                    'total_debited'     => MoneyService::formatToDecimals($pool->total_debited ?? '0', 2),
                    'low_balance_alert' => MoneyService::formatToDecimals($pool->low_balance_alert ?? '0', 2),
                    'is_low'            => $pool?->isLow() ?? false,
                ],
                'recent_ledger' => $ledger->map(fn($l) => [
                    'entry_type'    => $l->entry_type,
                    'amount'        => MoneyService::formatToDecimals($l->amount ?? '0', 2),
                    'balance_after' => MoneyService::formatToDecimals($l->balance_after ?? '0', 2),
                    'description'   => $l->description,
                    'created_at'    => $l->created_at,
                ]),
            ],
        ]);
    }

    // ─── Topup INR Pool ───────────────────────────────────────

    public function topupInrPool(Request $request): JsonResponse
    {
        $request->validate([
            'amount'      => ['required', 'numeric', 'gt:0'],
            'description' => ['required', 'string', 'max:500'],
        ]);

        $admin     = $request->attributes->get('admin');
        $amountStr = MoneyService::formatToDecimals((string) $request->amount, 2);

        DB::transaction(function () use ($amountStr, $request, $admin) {
            $pool = InrPool::lockForUpdate()->firstOrFail();

            $balanceBefore = MoneyService::formatToDecimals($pool->available_balance, 2);
            $balanceAfter  = MoneyService::add($balanceBefore, $amountStr, 2);

            DB::statement(
                'UPDATE inr_pool
                 SET available_balance = available_balance + ?,
                     total_credited    = total_credited + ?
                 WHERE id = ?',
                [$amountStr, $amountStr, $pool->id]
            );

            InrPoolLedger::create([
                'entry_type'     => 'credit_admin_topup',
                'amount'         => $amountStr,
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
                'reference_type' => 'admin',
                'description'    => $request->description,
                'created_by'     => 'admin:' . $admin->id,
            ]);
        });

        $admin->log('inr_pool_topup', [
            'new_values' => [
                'amount'      => $amountStr,
                'description' => $request->description,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => "INR pool topped up with ₹{$amountStr}",
        ]);
    }

    // ─── Topup Treasury ───────────────────────────────────────

    public function topupTreasury(Request $request): JsonResponse
    {
        $request->validate([
            'chain'       => ['required', 'in:BEP20,TRC20,ERC20'],
            'amount'      => ['required', 'numeric', 'gt:0'],
            'tx_hash'     => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:500'],
        ]);

        $admin     = $request->attributes->get('admin');
        $amountStr = MoneyService::formatToDecimals((string) $request->amount, 6);

        DB::transaction(function () use ($request, $amountStr, $admin) {
            $treasury = TreasuryWallet::where('chain', $request->chain)
                ->lockForUpdate()
                ->firstOrFail();

            $balanceBefore = MoneyService::formatToDecimals($treasury->cached_usdt_balance, 6);
            $balanceAfter  = MoneyService::add($balanceBefore, $amountStr, 6);

            DB::statement(
                'UPDATE treasury_wallets
                 SET cached_usdt_balance = cached_usdt_balance + ?,
                     balance_updated_at  = ?
                 WHERE id = ?',
                [$amountStr, now(), $treasury->id]
            );

            TreasuryLedger::create([
                'treasury_wallet_id' => $treasury->id,
                'chain'              => $request->chain,
                'entry_type'         => 'credit_admin_topup',
                'amount'             => $amountStr,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'reference_type'     => 'admin',
                'tx_hash'            => $request->tx_hash,
                'description'        => $request->description,
                'created_by'         => 'admin:' . $admin->id,
            ]);
        });

        $admin->log('treasury_topup', [
            'new_values' => [
                'chain'   => $request->chain,
                'amount'  => $amountStr,
                'tx_hash' => $request->tx_hash,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => "Treasury {$request->chain} topped up with {$amountStr} USDT",
        ]);
    }

    // ─── Topup Gas Wallet ─────────────────────────────────────

    public function topupGas(Request $request): JsonResponse
    {
        $request->validate([
            'chain'   => ['required', 'in:BEP20,TRC20,ERC20'],
            'amount'  => ['required', 'numeric', 'gt:0'],
            'tx_hash' => ['required', 'string', 'max:100'],
        ]);

        $admin     = $request->attributes->get('admin');
        $gasWallet = GasWallet::where('chain', $request->chain)->firstOrFail();
        $amountStr = MoneyService::formatToDecimals((string) $request->amount, 8);

        DB::statement(
            'UPDATE gas_wallets
             SET cached_native_balance = cached_native_balance + ?,
                 balance_updated_at    = ?
             WHERE id = ?',
            [$amountStr, now(), $gasWallet->id]
        );

        BlockchainTransaction::create([
            'uuid'         => Str::uuid(),
            'tx_type'      => 'gas_wallet_topup',
            'chain'        => $request->chain,
            'token'        => $gasWallet->native_token,
            'from_address' => 'admin_external',
            'to_address'   => $gasWallet->address,
            'amount'       => $amountStr,
            'tx_hash'      => $request->tx_hash,
            'status'       => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $admin->log('gas_wallet_topup', [
            'new_values' => [
                'chain'   => $request->chain,
                'amount'  => $amountStr,
                'tx_hash' => $request->tx_hash,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => "Gas wallet {$request->chain} topped up with {$amountStr} {$gasWallet->native_token}",
        ]);
    }

    // ─── System Settings ──────────────────────────────────────

    public function settings(): JsonResponse
    {
        $settings = SystemSetting::orderBy('group_name')
            ->orderBy('key')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $settings->groupBy('group_name'),
        ]);
    }

    // ─── Update System Setting ────────────────────────────────

    public function updateSetting(Request $request, string $key): JsonResponse
    {
        // Whitelist includes new native coin settings (Feature 3)
        $allowedKeys = [
            // Existing
            'api_timestamp_tolerance_seconds',
            'api_rate_limit_per_minute',
            'payment_expiry_minutes',
            'underpayment_tolerance_pct',
            'sweep_threshold_usdt',
            'gas_fee_multiplier',
            'gas_single_hop_buffer_pct',
            'required_confirmations_trc20',
            'required_confirmations_bep20',
            'required_confirmations_erc20',
            // Feature 3: native coin settings
            'required_confirmations_bnb',
            'required_confirmations_trx',
            'required_confirmations_eth',
            'sweep_threshold_bnb',
            'sweep_threshold_trx',
            'sweep_threshold_eth',
            'native_sweep_gas_reserve_bnb',
            'native_sweep_gas_reserve_trx',
            'native_sweep_gas_reserve_eth',
            'fee_bnb_gateway',
            'fee_trx_gateway',
            'fee_eth_gateway',
            'bnb_gateway_enabled',
            'trx_gateway_enabled',
            'eth_gateway_enabled',
        ];

        if (!in_array($key, $allowedKeys, true)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'INVALID_KEY',
                    'message' => "Setting '{$key}' is not editable via API",
                ],
            ], 422);
        }

        // Per-key validation rules
        $validationRules = [
            'api_timestamp_tolerance_seconds' => ['required', 'integer', 'min:60', 'max:3600'],
            'api_rate_limit_per_minute'        => ['required', 'integer', 'min:1', 'max:10000'],
            'payment_expiry_minutes'           => ['required', 'integer', 'min:5', 'max:1440'],
            'underpayment_tolerance_pct'       => ['required', 'numeric', 'min:0', 'max:5'],
            'sweep_threshold_usdt'             => ['required', 'numeric', 'min:0.1', 'max:10000'],
            'gas_fee_multiplier'               => ['required', 'numeric', 'min:1', 'max:20'],
            'gas_single_hop_buffer_pct'        => ['required', 'integer', 'min:0', 'max:100'],
            'required_confirmations_trc20'     => ['required', 'integer', 'min:1', 'max:100'],
            'required_confirmations_bep20'     => ['required', 'integer', 'min:1', 'max:100'],
            'required_confirmations_erc20'     => ['required', 'integer', 'min:1', 'max:100'],
            // Feature 3
            'required_confirmations_bnb'       => ['required', 'integer', 'min:1', 'max:100'],
            'required_confirmations_trx'       => ['required', 'integer', 'min:1', 'max:100'],
            'required_confirmations_eth'       => ['required', 'integer', 'min:1', 'max:100'],
            'sweep_threshold_bnb'              => ['required', 'numeric', 'min:0.001', 'max:1000'],
            'sweep_threshold_trx'              => ['required', 'numeric', 'min:1', 'max:1000000'],
            'sweep_threshold_eth'              => ['required', 'numeric', 'min:0.001', 'max:100'],
            'native_sweep_gas_reserve_bnb'     => ['required', 'numeric', 'min:0.0001', 'max:1'],
            'native_sweep_gas_reserve_trx'     => ['required', 'numeric', 'min:1', 'max:100'],
            'native_sweep_gas_reserve_eth'     => ['required', 'numeric', 'min:0.001', 'max:0.1'],
            'fee_bnb_gateway'                  => ['required', 'numeric', 'min:0', 'max:10'],
            'fee_trx_gateway'                  => ['required', 'numeric', 'min:0', 'max:10'],
            'fee_eth_gateway'                  => ['required', 'numeric', 'min:0', 'max:10'],
            'bnb_gateway_enabled'              => ['required', 'in:true,false'],
            'trx_gateway_enabled'              => ['required', 'in:true,false'],
            'eth_gateway_enabled'              => ['required', 'in:true,false'],
        ];

        $request->validate(['value' => $validationRules[$key]]);

        $admin    = $request->attributes->get('admin');
        $setting  = SystemSetting::where('key', $key)->firstOrFail();
        $oldValue = $setting->value;

        SystemSetting::set($key, $request->value);

        $admin->log('system_setting_updated', [
            'entity_type' => 'system_setting',
            'entity_id'   => $setting->id,
            'old_values'  => ['value' => $oldValue],
            'new_values'  => ['value' => $request->value],
        ]);

        return response()->json([
            'success' => true,
            'message' => "Setting '{$key}' updated",
        ]);
    }
}