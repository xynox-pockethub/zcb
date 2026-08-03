<?php
// routes/admin.php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\MerchantController;
use App\Http\Controllers\Admin\WalletController;
use App\Http\Controllers\Admin\SettlementController;
use App\Http\Controllers\Admin\NotificationController;


Route::prefix('admin')->name('admin.')->group(function () {

    // ── Guest Only ────────────────────────────────────────────
    Route::middleware(['guest:admin'])->group(function () {
        Route::post('/login', [AuthController::class, 'login'])
            ->name('login');
    });

    // ── Password verified, 2FA pending ───────────────────────
    Route::middleware(['auth:admin'])->group(function () {
        Route::post('/login/2fa', [AuthController::class, 'verify2fa'])
            ->name('2fa.verify');
    });

    // ── Fully authenticated ───────────────────────────────────
    Route::middleware(['admin.auth'])->group(function () {
        
        // ── Notifications ─────────────────────────────────────────
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Admin\NotificationController::class, 'index'])
                ->name('index');
            Route::get('/unread-count', [\App\Http\Controllers\Admin\NotificationController::class, 'unreadCount'])
                ->name('unread-count');
            Route::post('/{uuid}/read', [\App\Http\Controllers\Admin\NotificationController::class, 'markRead'])
                ->name('read');
            Route::post('/read-all', [\App\Http\Controllers\Admin\NotificationController::class, 'markAllRead'])
                ->name('read-all');
        });

        Route::post('/logout', [AuthController::class, 'logout'])
            ->name('logout');

        // ── Dashboard ─────────────────────────────────────────
        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->name('dashboard');

        // ── Merchants ─────────────────────────────────────────
        Route::prefix('merchants')->name('merchants.')->group(function () {
            Route::get('/',                         [MerchantController::class, 'index'])->name('index');
            Route::get('/{id}',                     [MerchantController::class, 'show'])->name('show');
            Route::patch('/{id}',                   [MerchantController::class, 'updateMerchant'])->name('update');
            Route::post('/{id}/suspend',            [MerchantController::class, 'suspend'])->name('suspend');
            Route::post('/{id}/unsuspend',          [MerchantController::class, 'unsuspend'])->name('unsuspend');
            Route::post('/{id}/adjust-balance',     [MerchantController::class, 'adjustBalance'])->name('adjust-balance');
            Route::patch('/{id}/payout-settings',   [MerchantController::class, 'updatePayoutSettings'])->name('payout-settings');
            Route::patch('/{id}/settlement-timing', [MerchantController::class, 'updateSettlementTiming'])->name('settlement-timing');
            Route::patch('/{id}/exchange-config',   [MerchantController::class, 'updateExchangeConfig'])->name('exchange-config');
            Route::post('/{id}/impersonate', [MerchantController::class, 'impersonate'])
                ->name('impersonate');
        });

        // ── KYC ───────────────────────────────────────────────
        Route::prefix('kyc')->name('kyc.')->group(function () {
            Route::get('/',                    [MerchantController::class, 'kycQueue'])->name('queue');
            Route::post('/{merchantId}/approve',[MerchantController::class, 'approveKyc'])->name('approve');
            Route::post('/{merchantId}/reject', [MerchantController::class, 'rejectKyc'])->name('reject');
        });

        // ── Payouts ───────────────────────────────────────────
        Route::prefix('payouts')->name('payouts.')->group(function () {
            Route::get('/',                          [MerchantController::class, 'pendingPayouts'])->name('index');
            Route::get('/manual-review',            [MerchantController::class, 'manualReviewPayouts'])->name('manual-review');
            Route::post('/{id}/approve',            [MerchantController::class, 'approvePayout'])->name('approve');
            Route::post('/{id}/reject',             [MerchantController::class, 'rejectPayout'])->name('reject');
            Route::post('/{id}/manual-review',      [MerchantController::class, 'resolveManualReviewPayout'])->name('manual-review.resolve');
        });

        // ── Wallets ───────────────────────────────────────────
        Route::prefix('wallets')->name('wallets.')->group(function () {
            Route::get('/overview',   [WalletController::class, 'overview'])->name('overview');
            Route::get('/main',       [WalletController::class, 'mainWallets'])->name('main');

            // Treasury routes — Feature 1 additions
            Route::prefix('treasury')->name('treasury.')->group(function () {
                Route::get('/',            [WalletController::class, 'treasuryWallets'])->name('index');
                Route::get('/balance',     [WalletController::class, 'treasuryLiveBalance'])->name('balance');
                Route::get('/withdrawals', [WalletController::class, 'treasuryWithdrawalHistory'])->name('withdrawals');
                Route::post('/topup',      [WalletController::class, 'topupTreasury'])->name('topup');

                // ── FEATURE 1: Treasury → External Withdrawal ─
                Route::post('/withdraw',   [WalletController::class, 'withdrawFromTreasury'])->name('withdraw');
            });

            Route::get('/gas',       [WalletController::class, 'gasWallets'])->name('gas');
            Route::post('/gas/topup',[WalletController::class, 'topupGas'])->name('gas.topup');

            Route::get('/inr-pool',        [WalletController::class, 'inrPool'])->name('inr-pool');
            Route::post('/inr-pool/topup', [WalletController::class, 'topupInrPool'])->name('inr-pool.topup');
        });

        // ── Withdrawal Addresses ──────────────────────────────
        Route::prefix('addresses')->name('addresses.')->group(function () {
            Route::get('/pending',      [MerchantController::class, 'pendingAddresses'])->name('pending');
            Route::post('/{id}/verify', [MerchantController::class, 'verifyAddress'])->name('verify');
        });

        // ── Late Payments ─────────────────────────────────────
        Route::prefix('late-payments')->name('late-payments.')->group(function () {
            Route::get('/',               [MerchantController::class, 'latePayments'])->name('index');
            Route::post('/{uuid}/credit', [MerchantController::class, 'creditLatePayment'])->name('credit');
            Route::post('/{uuid}/ignore', [MerchantController::class, 'ignoreLatePayment'])->name('ignore');
        });

        // ── FEATURE 2: Payin + Settlements ───────────────────
        Route::prefix('payin')->name('payin.')->group(function () {
            Route::get('/', [SettlementController::class, 'payin'])->name('index');

            // GET /admin/payin/{uuid}/invoice
            Route::get('/{uuid}/invoice', function (string $uuid) {
                $order = \App\Models\PaymentOrder::where('uuid', $uuid)
                    ->with('merchant:id,business_name,email,phone')
                    ->firstOrFail();

                return response()->json([
                    'success' => true,
                    'data'    => $order->getInvoiceData(),
                ]);
            })->name('invoice');
        });

        Route::prefix('settlements')->name('settlements.')->group(function () {
            Route::get('/',                        [SettlementController::class, 'settlements'])->name('index');
            Route::get('/{batchId}',               [SettlementController::class, 'showSettlement'])->name('show');
            Route::post('/{batchId}/hold',         [SettlementController::class, 'holdSettlement'])->name('hold');
            Route::post('/{batchId}/release',      [SettlementController::class, 'releaseHold'])->name('release');
            Route::post('/{batchId}/bank-settlement', [SettlementController::class, 'bankSettlement'])->name('bank-settlement');
            Route::post('/{batchId}/manual-release', [SettlementController::class, 'manualReleaseSettlement'])->name('manual-release');
            Route::post('/{batchId}/to-treasury',  [SettlementController::class, 'moveHeldToTreasury'])->name('to-treasury');
        });

        Route::prefix('conversions')->name('conversions.')->group(function () {
            Route::post('/{conversionUuid}/bank-settlement', [MerchantController::class, 'settleConvertedInrBankSettlement'])
                ->name('bank-settlement');
        });

        // ── System Settings ───────────────────────────────────
        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/',        [WalletController::class, 'settings'])->name('index');
            Route::patch('/{key}', [WalletController::class, 'updateSetting'])->name('update');
        });

        // ── Analytics ─────────────────────────────────────────
        Route::prefix('analytics')->name('analytics.')->group(function () {
            Route::get('/volume',    [DashboardController::class, 'volumeReport'])->name('volume');
            Route::get('/revenue',   [DashboardController::class, 'revenueReport'])->name('revenue');
            Route::get('/merchants', [DashboardController::class, 'merchantReport'])->name('merchants');
        });

        // ── Audit Logs ────────────────────────────────────────
        Route::get('/audit-logs', [DashboardController::class, 'auditLogs'])
            ->name('audit-logs');
    });
});