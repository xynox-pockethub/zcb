<?php
// routes/web.php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| WEB ROUTES
| The merchant panel, admin panel and payment pages are all API-driven.
| This file only handles health check and basic redirects.
|--------------------------------------------------------------------------
*/

// ── Health Check ──────────────────────────────────────────────────────────

Route::get('/health', function () {
    $checks = [];
    $status = 200;

    // Database
    try {
        \Illuminate\Support\Facades\DB::connection()->getPdo();
        $checks['database'] = 'ok';
    } catch (\Exception $e) {
        $checks['database'] = 'error';
        $status = 503;
    }

    // Redis / Cache
    try {
        \Illuminate\Support\Facades\Cache::put('health_check', 1, 5);
        \Illuminate\Support\Facades\Cache::get('health_check');
        $checks['cache'] = 'ok';
    } catch (\Exception $e) {
        $checks['cache'] = 'error';
        $status = 503;
    }

    // Queue (check failed_jobs table accessible)
    try {
        \Illuminate\Support\Facades\DB::table('failed_jobs')->count();
        $checks['queue_db'] = 'ok';
    } catch (\Exception $e) {
        $checks['queue_db'] = 'error';
    }

    return response()->json([
        'status'  => $status === 200 ? 'ok' : 'degraded',
        'checks'  => $checks,
        'version' => config('app.version', '1.0.0'),
        'env'     => config('app.env'),
        'time'    => now()->toIso8601String(),
    ], $status);
})->name('health');

// ── Root Redirect ─────────────────────────────────────────────────────────

Route::get('/', function () {
    return response()->json([
        'name'    => config('app.name'),
        'version' => '1.0.0',
        'status'  => 'operational',
    ]);
});

// ── Public Invoice View ───────────────────────────────────────
Route::get('/invoice/{identifier}', function (string $identifier) {
    $order = \App\Models\PaymentOrder::where('invoice_number', $identifier)
        ->orWhere('uuid', $identifier)
        ->whereNotNull('invoice_number')
        ->with('merchant:id,business_name,email,phone')
        ->firstOrFail();

    // For API/JSON request
    if (request()->expectsJson()) {
        return response()->json([
            'success' => true,
            'data'    => $order->getInvoiceData(),
        ]);
    }

    // For browser: return view
    return view('invoice.show', [
        'invoice' => $order->getInvoiceData(),
    ]);
})->name('invoice.show');

// ── Invoice PDF Download ──────────────────────────────────────
Route::get('/invoice/{identifier}/download', function (string $identifier) {
    $order = \App\Models\PaymentOrder::where('invoice_number', $identifier)
        ->orWhere('uuid', $identifier)
        ->whereNotNull('invoice_number')
        ->with('merchant:id,business_name,email,phone')
        ->firstOrFail();

    $invoiceData = $order->getInvoiceData();

    // Return JSON for now (PDF generation requires dompdf/snappy)
    // Frontend can generate PDF from this data
    return response()->json([
        'success' => true,
        'data'    => $invoiceData,
        'note'    => 'Use this data to generate PDF on frontend, or install dompdf for server-side PDF',
    ]);
})->name('invoice.download');