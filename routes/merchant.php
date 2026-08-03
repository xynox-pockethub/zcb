<?php
// routes/merchant.php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Merchant\AuthController;
use App\Http\Controllers\Merchant\DashboardController;
use App\Http\Controllers\Merchant\PaymentController;
use App\Http\Controllers\Merchant\PayoutController;
use App\Http\Controllers\Merchant\WalletController;
use App\Http\Controllers\Merchant\ApiKeyController;
use App\Http\Controllers\Merchant\WebhookController;
use App\Http\Controllers\Merchant\SecurityController;
use App\Http\Controllers\Merchant\ExchangeController;
use App\Http\Controllers\Merchant\SettlementWalletController;

/*
|--------------------------------------------------------------------------
| MERCHANT ROUTES
| Base URL: /merchant
|--------------------------------------------------------------------------
*/

Route::prefix('merchant')->name('merchant.')->group(function () {

    Route::get('/impersonate/{token}', [AuthController::class, 'handleImpersonation'])
        ->name('merchant.impersonate')
        ->middleware('throttle:10,1'); 

    

    // ── Guest Only ────────────────────────────────────────────
    Route::middleware(['guest:merchant'])->group(function () {

        Route::post('/forgot-password', [AuthController::class, 'requestPasswordReset'])
            ->name('forgot-password');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])
            ->name('reset-password');

        // POST /merchant/register
        Route::post('/register', [AuthController::class, 'register'])
            ->name('register');

        // POST /merchant/verify/email
        Route::post('/verify/email', [AuthController::class, 'verifyEmail'])
            ->name('verify.email');

        // POST /merchant/verify/email/resend
        Route::post('/verify/email/resend', [AuthController::class, 'resendEmailOtp'])
            ->name('verify.email.resend');

        // POST /merchant/login
        Route::post('/login', [AuthController::class, 'login'])
            ->name('login');

        // POST /merchant/login/2fa
        Route::post('/login/2fa', [AuthController::class, 'verify2faLogin'])
            ->name('login.2fa');
    });

    // ── Authenticated ─────────────────────────────────────────
    Route::middleware(['merchant.auth'])->group(function () {
        // ── KYC ──────────────────────────────────────────────────
        Route::prefix('kyc')->name('kyc.')->group(function () {
            Route::post('/submit', [\App\Http\Controllers\Merchant\KycController::class, 'submit'])
                ->name('submit');
            Route::get('/status', [\App\Http\Controllers\Merchant\KycController::class, 'status'])
                ->name('status');
        });
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Merchant\NotificationController::class, 'index'])
                ->name('index');
            Route::get('/unread-count', [\App\Http\Controllers\Merchant\NotificationController::class, 'unreadCount'])
                ->name('unread-count');
            Route::post('/{uuid}/read', [\App\Http\Controllers\Merchant\NotificationController::class, 'markRead'])
                ->name('read');
            Route::post('/read-all', [\App\Http\Controllers\Merchant\NotificationController::class, 'markAllRead'])
                ->name('read-all');
            Route::get('/preferences', [\App\Http\Controllers\Merchant\NotificationController::class, 'preferences'])
                ->name('preferences');
            Route::patch('/preferences', [\App\Http\Controllers\Merchant\NotificationController::class, 'updatePreferences'])
                ->name('preferences.update');
        });

        Route::get('/impersonation-status', [AuthController::class, 'impersonationStatus'])
            ->name('merchant.impersonation-status');

        // POST /merchant/logout
        Route::post('/logout', [AuthController::class, 'logout'])
            ->name('logout');

        // GET /merchant/dashboard
        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->name('dashboard');

        // ── Invoices ──────────────────────────────────────────────
        Route::prefix('invoices')->name('invoices.')->group(function () {

            // GET /merchant/invoices
            Route::get('/', [\App\Http\Controllers\Merchant\InvoiceController::class, 'index'])
                ->name('index');

            // GET /merchant/invoices/{invoiceNumber}
            Route::get('/{identifier}', [\App\Http\Controllers\Merchant\InvoiceController::class, 'show'])
                ->name('show');
        });

        // ── Payments ──────────────────────────────────────────
        Route::prefix('payments')->name('payments.')->group(function () {

            // GET  /merchant/payments
            Route::get('/', [PaymentController::class, 'index'])
                ->name('index');

            // POST /merchant/payments
            Route::post('/', [PaymentController::class, 'store'])
                ->name('store');

            // GET  /merchant/payments/{uuid}
            Route::get('/{uuid}', [PaymentController::class, 'show'])
                ->name('show');

            // POST /merchant/payments/{uuid}/accept-partial
            Route::post('/{uuid}/accept-partial', [PaymentController::class, 'acceptPartial'])
                ->name('accept-partial');
        });

        // ── Payouts ───────────────────────────────────────────
        Route::prefix('payouts')->name('payouts.')->group(function () {

            // GET  /merchant/payouts
            Route::get('/', [PayoutController::class, 'index'])
                ->name('index');

            // POST /merchant/payouts
            Route::post('/', [PayoutController::class, 'store'])
                ->name('store');

            // GET  /merchant/payouts/{uuid}
            Route::get('/{uuid}', [PayoutController::class, 'show'])
                ->name('show');
        });

        // ── Conversion Deposits ───────────────────────────────
        Route::post('/conversion-deposits', [\App\Http\Controllers\Merchant\ConversionDepositController::class, 'create'])
            ->name('merchant.conversion-deposits.create');

        // ── Exchange ──────────────────────────────────────────
        Route::prefix('exchange')->name('exchange.')->group(function () {

            // GET  /merchant/exchange/rate
            Route::get('/rate', [ExchangeController::class, 'getRate'])
                ->name('rate');

            // Merchant's own INR deposit for exchange (available to both account types)
            Route::post('/deposits/inr', [ExchangeController::class, 'createInrDeposit'])
                ->name('deposits.inr');

            // POST /merchant/exchange/convert
            Route::post('/convert', [ExchangeController::class, 'convert'])
                ->name('convert');

            // GET  /merchant/exchange/history
            Route::get('/history', [ExchangeController::class, 'history'])
                ->name('history');
        });

        // ── Wallet Addresses ──────────────────────────────────
        Route::prefix('wallet')->name('wallet.')->group(function () {

            // GET  /merchant/wallet/addresses
            Route::get('/addresses', [WalletController::class, 'addresses'])
                ->name('addresses');

            // POST /merchant/wallet/addresses
            Route::post('/addresses', [WalletController::class, 'addAddress'])
                ->name('addresses.add');

            // PATCH /merchant/wallet/addresses/{id}/primary
            Route::patch('/addresses/{id}/primary', [WalletController::class, 'setPrimary'])
                ->name('addresses.primary');

            // DELETE /merchant/wallet/addresses/{id}
            Route::delete('/addresses/{id}', [WalletController::class, 'deleteAddress'])
                ->name('addresses.delete');
        });

        // ── Bank Accounts ─────────────────────────────────────
        Route::prefix('bank-accounts')->name('bank.')->group(function () {

            // GET  /merchant/bank-accounts
            Route::get('/', [WalletController::class, 'bankAccounts'])
                ->name('index');

            // POST /merchant/bank-accounts
            Route::post('/', [WalletController::class, 'addBankAccount'])
                ->name('add');
        });

        // ── API Keys ──────────────────────────────────────────
        Route::prefix('api-keys')->name('api-keys.')->group(function () {

            // GET  /merchant/api-keys
            Route::get('/', [ApiKeyController::class, 'index'])
                ->name('index');

            // POST /merchant/api-keys
            Route::post('/', [ApiKeyController::class, 'store'])
                ->name('store');

            // POST /merchant/api-keys/{id}/rotate
            Route::post('/{id}/rotate', [ApiKeyController::class, 'rotate'])
                ->name('rotate');

            // DELETE /merchant/api-keys/{id}
            Route::delete('/{id}', [ApiKeyController::class, 'revoke'])
                ->name('revoke');
        });

        // ── Webhooks ──────────────────────────────────────────
        Route::prefix('webhooks')->name('webhooks.')->group(function () {

            // GET  /merchant/webhooks
            Route::get('/', [WebhookController::class, 'show'])
                ->name('show');

            // POST /merchant/webhooks
            Route::post('/', [WebhookController::class, 'save'])
                ->name('save');

            // POST /merchant/webhooks/secret/regenerate
            Route::post('/secret/regenerate', [WebhookController::class, 'regenerateSecret'])
                ->name('secret.regenerate');

            // POST /merchant/webhooks/test
            Route::post('/test', [WebhookController::class, 'test'])
                ->name('test');

            // GET  /merchant/webhooks/history
            Route::get('/history', [WebhookController::class, 'history'])
                ->name('history');
        });

        // ── Security ──────────────────────────────────────────
        Route::prefix('security')->name('security.')->group(function () {

            // POST /merchant/security/password
            Route::post('/password', [SecurityController::class, 'changePassword'])
                ->name('password');

            // GET  /merchant/security/2fa/status
            Route::get('/2fa/status', [SecurityController::class, 'twoFaStatus'])
                ->name('2fa.status');

            // GET  /merchant/security/2fa/setup
            Route::get('/2fa/setup', [SecurityController::class, 'setup2fa'])
                ->name('2fa.setup');

            // POST /merchant/security/2fa/enable
            Route::post('/2fa/enable', [SecurityController::class, 'enable2fa'])
                ->name('2fa.enable');

            // POST /merchant/security/2fa/disable
            Route::post('/2fa/disable', [SecurityController::class, 'disable2fa'])
                ->name('2fa.disable');

            // GET  /merchant/security/2fa/recovery-codes/count
            Route::get('/2fa/recovery-codes/count', [SecurityController::class, 'recoveryCodesCount'])
                ->name('2fa.recovery-codes.count');

            // POST /merchant/security/2fa/recovery-codes
            Route::post('/2fa/recovery-codes', [SecurityController::class, 'regenerateRecoveryCodes'])
                ->name('2fa.recovery-codes');

            // GET  /merchant/security/login-history
            Route::get('/login-history', [SecurityController::class, 'loginHistory'])
                ->name('login-history');
        });

        // ── Settlement Wallet ─────────────────────────────────
        Route::prefix('settlement-wallet')->name('settlement-wallet.')->group(function () {

            // GET /merchant/settlement-wallet
            Route::get('/', [SettlementWalletController::class, 'index'])
                ->name('index');

            // GET /merchant/settlement-wallet/ledger
            Route::get('/ledger', [SettlementWalletController::class, 'ledger'])
                ->name('ledger');

            // GET /merchant/settlement-wallet/pending-credits
            Route::get('/pending-credits', [SettlementWalletController::class, 'pendingCredits'])
                ->name('pending-credits');

            // GET /merchant/settlement-wallet/summary
            Route::get('/summary', [SettlementWalletController::class, 'summary'])
                ->name('summary');
        });
    });
});

/*
|--------------------------------------------------------------------------
| CUSTOMER PAYMENT PAGE ROUTES
| Public — no merchant auth required
| Base URL: /pay
|--------------------------------------------------------------------------
*/

Route::prefix('pay')->name('payment.')->group(function () {

    // GET /pay/{uuid}
    // Customer payment page
    Route::get('/{uuid}', function (string $uuid) {
        $order = \App\Models\PaymentOrder::where('uuid', $uuid)
            ->whereIn('status', [
                'awaiting_payment',
                'detecting',
                'confirming',
                'partial',
            ])
            ->firstOrFail();

        // Return view for frontend SPA or server-rendered page
        return view('payment.page', [
            'order_uuid'      => $order->uuid,
            'expires_at'      => $order->expires_at,
            'amount'          => \App\Services\MoneyService::formatToDecimals(
                $order->total_pay_amount, 6
            ),
            'deposit_address' => $order->deposit_address,
            'chain'           => $order->chain,
            'currency'        => $order->currency,
        ]);
    })->name('page');

    // GET /pay/{uuid}/qr
    // QR code PNG image for payment page
    Route::get('/{uuid}/qr', function (string $uuid) {
        $order = \App\Models\PaymentOrder::where('uuid', $uuid)
            ->whereNotNull('deposit_address')
            ->firstOrFail();

        // Build QR string per chain
        $qrString = match ($order->chain) {
            'TRC20' => "tron:{$order->deposit_address}" .
                       "?amount=" . \App\Services\MoneyService::formatToDecimals($order->total_pay_amount, 6) .
                       "&token=USDT",
            'BEP20',
            'ERC20' => "ethereum:{$order->deposit_address}" .
                       "?amount=" . \App\Services\MoneyService::formatToDecimals($order->total_pay_amount, 6) .
                       "&token=USDT",
            default => $order->deposit_address,
        };

        // Generate PNG QR code using BaconQrCode
        try {
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(300),
                new \BaconQrCode\Renderer\Image\ImagickImageBackEnd()
            );
            $writer = new \BaconQrCode\Writer($renderer);
            $png    = $writer->writeString($qrString);

            return response($png, 200)
                ->header('Content-Type', 'image/png')
                ->header('Cache-Control', 'public, max-age=300');

        } catch (\Exception $e) {
            // Fallback to SVG if Imagick not available
            $renderer = new \BaconQrCode\Renderer\ImageRenderer(
                new \BaconQrCode\Renderer\RendererStyle\RendererStyle(300),
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
            );
            $writer = new \BaconQrCode\Writer($renderer);
            $svg    = $writer->writeString($qrString);

            return response($svg, 200)
                ->header('Content-Type', 'image/svg+xml')
                ->header('Cache-Control', 'public, max-age=300');
        }
    })->name('qr');
});