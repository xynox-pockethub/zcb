<?php
// app/Models/PaymentOrder.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentOrder extends Model
{
    protected $fillable = [
        'uuid', 'merchant_id', 'service_type',
        'merchant_order_id', 'currency', 'chain',
        // Feature 3: token_type + native amounts
        'token_type', 'native_amount', 'usd_equivalent', 'usdt_equivalent',
        'requested_amount', 'gas_fee_usdt', 'total_pay_amount',
        'platform_fee_percentage', 'platform_fee_amount', 'net_merchant_amount',
        'deposit_address', 'hd_address_id', 'received_amount',
        'payment_tx_hash', 'payment_block_number', 'payment_confirmations',
        'required_confirmations', 'payment_confirmed_at',
        'sweep_status', 'sweep_gas_tx_hash', 'sweep_tx_hash',
        'swept_at', 'sweep_retry_count',
        'inr_payment_method', 'inr_provider', 'inr_payment_purpose',
        'payu_order_id', 'payu_payment_id', 'payu_transaction_id', 'payu_raw_response',
        'indpay_order_id', 'indpay_upi_uri', 'indpay_raw_response', 'indpay_utr', 'provider_verified_at',
        'is_partial', 'partial_shortfall', 'partial_action',
        'partial_decided_at', 'partial_decided_by',
        'is_late_payment', 'late_payment_action',
        'late_payment_handled_by', 'late_payment_handled_at',
        'credit_queue_id', 'status', 'expires_at',
        'customer_email', 'customer_name', 'customer_phone',
        'description', 'metadata', 'callback_url',
        'callback_status', 'callback_attempts', 'last_callback_at',
        'created_via',
    ];

    protected $casts = [
        'requested_amount'       => 'decimal:6',
        'gas_fee_usdt'           => 'decimal:6',
        'total_pay_amount'       => 'decimal:6',
        'platform_fee_percentage'=> 'decimal:4',
        'platform_fee_amount'    => 'decimal:6',
        'net_merchant_amount'    => 'decimal:6',
        'received_amount'        => 'decimal:6',
        'partial_shortfall'      => 'decimal:6',
        // Feature 3
        'native_amount'          => 'decimal:18',
        'usd_equivalent'         => 'decimal:6',
        'usdt_equivalent'        => 'decimal:6',
        'is_partial'             => 'boolean',
        'is_late_payment'        => 'boolean',
        'payment_confirmed_at'   => 'datetime',
        'swept_at'               => 'datetime',
        'partial_decided_at'     => 'datetime',
        'late_payment_handled_at'=> 'datetime',
        'expires_at'             => 'datetime',
        'last_callback_at'       => 'datetime',
        'payu_raw_response'      => 'array',
        'indpay_raw_response'    => 'array',
        'provider_verified_at'   => 'datetime',
        'metadata'               => 'array',
    ];

    /**
     * Generate invoice number on payment confirmation.
     * Format: INV-{YEAR}-{PADDED_COUNTER}
     * Example: INV-2024-00001
     *
     * Counter is atomic via DB update.
     */
    public function generateInvoiceNumber(): string
    {
        if ($this->invoice_number) {
            return $this->invoice_number;
        }

        // Atomic counter increment
        $counter = \Illuminate\Support\Facades\DB::table('system_settings')
            ->where('key', 'invoice_counter')
            ->lockForUpdate()
            ->value('value');

        $nextCounter = ((int) $counter) + 1;

        \Illuminate\Support\Facades\DB::table('system_settings')
            ->where('key', 'invoice_counter')
            ->update(['value' => (string) $nextCounter]);

        $year          = date('Y');
        $invoiceNumber = "INV-{$year}-" . str_pad($nextCounter, 6, '0', STR_PAD_LEFT);

        $this->update([
            'invoice_number'       => $invoiceNumber,
            'invoice_generated_at' => now(),
        ]);

        return $invoiceNumber;
    }

    /**
     * Get formatted invoice data.
     */
    public function getInvoiceData(): array
    {
        $decimals = $this->getTokenDecimals();

        return [
            'invoice_number'   => $this->invoice_number,
            'invoice_date'     => $this->invoice_generated_at ?? $this->payment_confirmed_at ?? $this->created_at,
            'payment_id'       => $this->uuid,
            'order_id'         => $this->merchant_order_id,

            // Merchant
            'merchant'         => [
                'id'            => $this->merchant_id,
                'business_name' => $this->merchant?->business_name,
                'email'         => $this->merchant?->email,
            ],

            // Customer
            'customer'         => [
                'name'  => $this->customer_name,
                'email' => $this->customer_email,
                'phone' => $this->customer_phone,
            ],

            // Payment details
            'currency'         => $this->currency,
            'chain'            => $this->chain,
            'token_type'       => $this->token_type ?? 'stablecoin',

            // Amounts
            'requested_amount' => \App\Services\MoneyService::formatToDecimals($this->requested_amount, $decimals),
            'gas_fee'          => \App\Services\MoneyService::formatToDecimals($this->gas_fee_usdt, 6),
            'total_paid'       => \App\Services\MoneyService::formatToDecimals($this->total_pay_amount, $decimals),
            'platform_fee'     => \App\Services\MoneyService::formatToDecimals($this->platform_fee_amount, $decimals),
            'platform_fee_pct' => \App\Services\MoneyService::formatToDecimals($this->platform_fee_percentage, 4),
            'net_amount'       => \App\Services\MoneyService::formatToDecimals($this->net_merchant_amount, $decimals),
            'received_amount'  => $this->received_amount
                ? \App\Services\MoneyService::formatToDecimals($this->received_amount, $decimals)
                : null,

            // Transaction
            'deposit_address'  => $this->deposit_address,
            'tx_hash'          => $this->payment_tx_hash,
            'confirmations'    => $this->payment_confirmations,

            // Status
            'status'           => $this->getInvoiceStatus(),
            'is_partial'       => $this->is_partial,
            'is_late_payment'  => $this->is_late_payment,

            // Timestamps
            'created_at'       => $this->created_at,
            'paid_at'          => $this->payment_confirmed_at,
            'expired_at'       => $this->expires_at,
            'settled_at'       => $this->swept_at,

            // Description
            'description'      => $this->description,
            'metadata'         => $this->metadata,
        ];
    }

    /**
     * Map payment status to invoice status.
     */
    public function getInvoiceStatus(): string
    {
        return match ($this->status) {
            'awaiting_payment'          => 'unpaid',
            'detecting', 'confirming'   => 'processing',
            'partial'                   => 'partially_paid',
            'confirmed', 'sweeping',
            'completed'                 => 'paid',
            'expired'                   => 'expired',
            'failed'                    => 'failed',
            'late_payment'              => 'late_payment',
            default                     => $this->status,
        };
    }

    // ─── Relationships ────────────────────────────────────────

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function hdAddress()
    {
        return $this->hasOne(HdDepositAddress::class);
    }

    public function creditQueueEntry()
    {
        return $this->hasOne(CreditQueue::class);
    }

    public function blockchainTransactions()
    {
        return $this->hasMany(BlockchainTransaction::class);
    }

    public function inrTransaction()
    {
        return $this->hasOne(InrTransaction::class);
    }

    // ─── Type Helpers ─────────────────────────────────────────

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isConfirmed(): bool
    {
        return in_array($this->status, ['confirmed', 'sweeping', 'completed']);
    }

    public function needsSweep(): bool
    {
        return in_array($this->service_type, ['usdt_gateway', 'native_coin_gateway'])
            && $this->sweep_status === 'pending';
    }

    // Feature 3: native coin helpers
    public function isNativeCoin(): bool
    {
        return $this->token_type === 'native_coin';
    }

    public function isUsdtPayment(): bool
    {
        return $this->currency === 'USDT';
    }

    public function getTokenDecimals(): int
    {
        return match (strtoupper($this->currency)) {
            'BNB', 'ETH' => 18,
            'TRX', 'USDT'=> 6,
            'INR'        => 2,
            default      => 6,
        };
    }

    public function isAmountValid($received): bool
    {
        $decimals     = $this->getTokenDecimals();
        $tolerancePct = \App\Models\SystemSetting::get('underpayment_tolerance_pct', 0.5);
        $factor       = \App\Services\MoneyService::sub(
            '1',
            \App\Services\MoneyService::div($tolerancePct, '100', 8),
            8
        );
        $minRequired  = \App\Services\MoneyService::mul(
            (string) $this->total_pay_amount, $factor, $decimals
        );
        $receivedStr  = \App\Services\MoneyService::formatToDecimals($received, $decimals);

        return bccomp($receivedStr, $minRequired, $decimals) >= 0;
    }
}