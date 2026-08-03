<?php
// routes/api.php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Webhook\TatumController;
use App\Http\Controllers\Webhook\KmsApprovalController;
use App\Http\Controllers\Webhook\IndpayController;

/*
|--------------------------------------------------------------------------
| EXTERNAL API ROUTES
| Base URL: /api/v1
| Auth: X-API-Key + HMAC signature (ApiAuthentication middleware)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ── Authenticated API ─────────────────────────────────────
    Route::middleware(['api.auth'])->group(function () {

        // ── Payments ─────────────────────────────────────────
        Route::prefix('payments')->group(function () {

            // POST /api/v1/payments
            // Create new USDT payment order
            // Requires: can_create_payment permission
            Route::post('/', [PaymentController::class, 'store'])
                ->name('api.payments.store');

            // GET /api/v1/payments/{uuid}
            // Get payment order details
            // Requires: can_read_payment permission
            Route::get('/{uuid}', [PaymentController::class, 'show'])
                ->name('api.payments.show');

            // GET /api/v1/payments/{uuid}/status
            // Get payment status (for merchant polling)
            // Requires: can_read_payment permission
            Route::get('/{uuid}/status', [PaymentController::class, 'status'])
                ->name('api.payment.status');
        });

        // ── Balance ───────────────────────────────────────────

        // GET /api/v1/balance
        // Get merchant settlement wallet balances
        // Requires: can_read_balance permission
        Route::get('/balance', [PaymentController::class, 'balance'])
            ->name('api.balance');
    });
});

/*
|--------------------------------------------------------------------------
| WEBHOOK RECEIVER ROUTES
| Called by external providers (Tatum)
| No merchant auth — provider-specific signature verification inside
|--------------------------------------------------------------------------
*/

Route::prefix('webhooks')->group(function () {

    // POST /webhooks/tatum
    // Receives ADDRESS_EVENT notifications from Tatum
    // Verification: x-payload-hash header (HMAC-SHA256)
    Route::post('/tatum', [TatumController::class, 'handle'])
        ->name('webhooks.tatum');

    // Configure this public HTTPS URL in the Indpay merchant panel.
    // Callback data is never trusted for a balance credit; it only triggers
    // a server-to-server Indpay status verification.
    Route::post('/indpay/payin', [IndpayController::class, 'payin'])
        ->name('webhooks.indpay.payin');
});

/*
|--------------------------------------------------------------------------
| KMS APPROVAL ENDPOINT
| Called by Tatum KMS daemon before signing each transaction
| IP whitelist enforced inside KmsApprovalController
| Returns 200 = approve, anything else = reject
|--------------------------------------------------------------------------
*/

Route::get('/kms-approve/{transactionId}', [
    KmsApprovalController::class, 'approve',
])->name('kms.approve');