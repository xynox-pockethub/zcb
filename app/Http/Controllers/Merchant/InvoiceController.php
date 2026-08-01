<?php
// app/Http/Controllers/Merchant/InvoiceController.php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\PaymentOrder;
use App\Services\MoneyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    // ─── List Invoices ────────────────────────────────────────

    /**
     * GET /merchant/invoices
     *
     * Lists all payment orders that have invoice numbers
     * (confirmed/completed payments only).
     *
     * Filters: status, currency, chain, date range, customer_email
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status'         => ['sometimes', 'in:paid,partially_paid,expired,late_payment'],
            'currency'       => ['sometimes', 'in:USDT,BNB,TRX,ETH'],
            'chain'          => ['sometimes', 'in:BEP20,TRC20,ERC20'],
            'from_date'      => ['sometimes', 'date'],
            'to_date'        => ['sometimes', 'date', 'after_or_equal:from_date'],
            'customer_email' => ['sometimes', 'email'],
            'search'         => ['sometimes', 'string', 'max:100'],
            'per_page'       => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $merchant = $request->attributes->get('merchant');

        $query = PaymentOrder::where('merchant_id', $merchant->id)
            ->whereNotNull('invoice_number')
            ->orderByDesc('invoice_generated_at');

        if ($request->filled('status')) {
            $statusMap = [
                'paid'           => ['confirmed', 'sweeping', 'completed'],
                'partially_paid' => ['partial'],
                'expired'        => ['expired'],
                'late_payment'   => ['late_payment'],
            ];
            $query->whereIn('status', $statusMap[$request->status] ?? []);
        }

        if ($request->filled('currency')) {
            $query->where('currency', strtoupper($request->currency));
        }

        if ($request->filled('chain')) {
            $query->where('chain', strtoupper($request->chain));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        if ($request->filled('customer_email')) {
            $query->where('customer_email', $request->customer_email);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('merchant_order_id', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_email', 'like', "%{$search}%")
                  ->orWhere('payment_tx_hash', 'like', "%{$search}%");
            });
        }

        $invoices = $query->paginate($request->input('per_page', 20));

        // Summary stats
        $summary = PaymentOrder::where('merchant_id', $merchant->id)
            ->whereNotNull('invoice_number')
            ->when($request->filled('from_date'),
                fn($q) => $q->whereDate('created_at', '>=', $request->from_date))
            ->when($request->filled('to_date'),
                fn($q) => $q->whereDate('created_at', '<=', $request->to_date))
            ->selectRaw('
                currency,
                COUNT(*) as total_invoices,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN 1 ELSE 0 END) as paid_count,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN requested_amount ELSE 0 END) as paid_volume,
                SUM(CASE WHEN status IN ("confirmed","sweeping","completed") THEN net_merchant_amount ELSE 0 END) as net_volume
            ')
            ->groupBy('currency')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'invoices'   => $invoices->map(fn($order) => $this->formatInvoiceRow($order)),
                'pagination' => [
                    'total'        => $invoices->total(),
                    'per_page'     => $invoices->perPage(),
                    'current_page' => $invoices->currentPage(),
                    'last_page'    => $invoices->lastPage(),
                ],
                'summary' => $summary->map(fn($s) => [
                    'currency'       => $s->currency,
                    'total_invoices' => (int) $s->total_invoices,
                    'paid_count'     => (int) $s->paid_count,
                    'paid_volume'    => MoneyService::formatToDecimals(
                        $s->paid_volume ?? '0',
                        $s->currency === 'INR' ? 2 : ($s->currency === 'USDT' || $s->currency === 'TRX' ? 6 : 18)
                    ),
                    'net_volume'     => MoneyService::formatToDecimals(
                        $s->net_volume ?? '0',
                        $s->currency === 'INR' ? 2 : ($s->currency === 'USDT' || $s->currency === 'TRX' ? 6 : 18)
                    ),
                ]),
            ],
        ]);
    }

    // ─── Single Invoice Detail ────────────────────────────────

    /**
     * GET /merchant/invoices/{invoiceNumber}
     *
     * Get full invoice detail by invoice number or UUID.
     */
    public function show(Request $request, string $identifier): JsonResponse
    {
        $merchant = $request->attributes->get('merchant');

        $order = PaymentOrder::where('merchant_id', $merchant->id)
            ->where(function ($q) use ($identifier) {
                $q->where('invoice_number', $identifier)
                  ->orWhere('uuid', $identifier);
            })
            ->with('merchant:id,business_name,email,phone')
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data'    => $order->getInvoiceData(),
        ]);
    }

    // ─── Format Invoice Row ───────────────────────────────────

    private function formatInvoiceRow(PaymentOrder $order): array
    {
        $decimals = $order->getTokenDecimals();

        return [
            'invoice_number'   => $order->invoice_number,
            'payment_id'       => $order->uuid,
            'order_id'         => $order->merchant_order_id,
            'currency'         => $order->currency,
            'chain'            => $order->chain,
            'customer_name'    => $order->customer_name,
            'customer_email'   => $order->customer_email,
            'requested_amount' => MoneyService::formatToDecimals($order->requested_amount, $decimals),
            'net_amount'       => MoneyService::formatToDecimals($order->net_merchant_amount, $decimals),
            'status'           => $order->getInvoiceStatus(),
            'tx_hash'          => $order->payment_tx_hash,
            'created_at'       => $order->created_at,
            'paid_at'          => $order->payment_confirmed_at,
        ];
    }
}