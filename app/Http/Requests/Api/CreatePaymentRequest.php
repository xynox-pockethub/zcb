<?php
// app/Http/Requests/Api/CreatePaymentRequest.php

namespace App\Http\Requests\Api;

use App\Models\SystemSetting;
use App\Services\TatumService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchant = $this->attributes->get('merchant');
        $currency = strtoupper($this->input('currency', ''));
        $isUsdt   = $currency === 'USDT';
        $isNative = TatumService::isNativeCoin($currency);

        $rules = [
            'order_id'       => [
                'required', 'string', 'max:255',
                'regex:/^[a-zA-Z0-9\-_]+$/',
            ],
            // Feature 3: Extended currency to include native coins
            'currency'       => ['required', 'in:USDT,INR,BNB,TRX,ETH'],
            'amount'         => ['required', 'numeric', 'gt:0'],
            'description'    => ['sometimes', 'nullable', 'string', 'max:500'],
            'customer_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'customer_name'  => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'callback_url'   => ['sometimes', 'nullable', 'url', 'max:500'],
            'metadata'       => ['sometimes', 'nullable', 'array'],
            'metadata.*'     => ['sometimes', 'scalar'],
        ];

        // Chain required for USDT and native coins
        if ($isUsdt || $isNative) {
            $rules['chain'] = ['required', 'in:BEP20,TRC20,ERC20'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'order_id.required'    => 'order_id is required',
            'order_id.max'         => 'order_id must not exceed 255 characters',
            'order_id.regex'       => 'order_id may only contain letters, numbers, hyphens and underscores',
            'amount.required'      => 'amount is required',
            'amount.numeric'       => 'amount must be a valid number',
            'amount.gt'            => 'amount must be greater than zero',
            'currency.required'    => 'currency is required',
            'currency.in'          => 'currency must be USDT, INR, BNB, TRX, or ETH',
            'chain.required'       => 'chain is required for USDT and native coin payments',
            'chain.in'             => 'chain must be BEP20, TRC20, or ERC20',
            'callback_url.url'     => 'callback_url must be a valid URL',
            'metadata.array'       => 'metadata must be a JSON object',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) return;

                $merchant = $this->attributes->get('merchant');
                $currency = strtoupper($this->input('currency'));
                $chain    = strtoupper($this->input('chain', ''));
                $isNative = TatumService::isNativeCoin($currency);

                // ── Account type vs currency check ────────────
                if ($merchant->isUsdt() && !in_array($currency, ['USDT', 'BNB', 'TRX', 'ETH'])) {
                    $validator->errors()->add('currency',
                        'USDT account can only accept USDT or native coin payments'
                    );
                    return;
                }

                if ($merchant->isInr() && $currency !== 'INR') {
                    $validator->errors()->add('currency',
                        'INR account can only accept INR payments'
                    );
                    return;
                }

                // ── KYC check for INR ──────────────────────────
                if ($merchant->isInr() && !$merchant->isKycApproved()) {
                    $validator->errors()->add('currency',
                        'KYC approval required before accepting INR payments'
                    );
                    return;
                }

                // Indpay Deep Link requires customer identity/contact data. It is
                // intentionally validated by our API rather than accepted as an
                // optional provider-side default.
                if ($currency === 'INR') {
                    foreach (['customer_name', 'customer_email', 'customer_phone'] as $field) {
                        if (blank($this->input($field))) {
                            $validator->errors()->add($field,
                                'Customer ' . str_replace('customer_', '', $field) . ' is required for INR payments'
                            );
                        }
                    }
                }

                // ── Feature 3: Native coin chain validation ────
                // BNB can only be on BEP20, TRX on TRC20, ETH on ERC20
                if ($isNative && $chain) {
                    $validChainMap = [
                        'BNB' => 'BEP20',
                        'TRX' => 'TRC20',
                        'ETH' => 'ERC20',
                    ];

                    $expectedChain = $validChainMap[$currency] ?? null;
                    if ($expectedChain && $chain !== $expectedChain) {
                        $validator->errors()->add('chain',
                            "{$currency} payments must use chain {$expectedChain}, not {$chain}"
                        );
                        return;
                    }
                }

                // ── Feature 3: Check native coin gateway enabled ─
                if ($isNative) {
                    $enabledKey = strtolower($currency) . '_gateway_enabled';
                    if (!SystemSetting::get($enabledKey, true)) {
                        $validator->errors()->add('currency',
                            "{$currency} payments are currently disabled"
                        );
                        return;
                    }
                }

                // ── Amount range check ─────────────────────────
                if ($currency === 'INR') {
                    $min    = SystemSetting::get('inr_min_payin', 100);
                    $max    = SystemSetting::get('inr_max_payin', 500000);
                    $amount = (float) $this->input('amount');

                    if ($amount < $min) {
                        $validator->errors()->add('amount',
                            "Minimum INR payment amount is ₹{$min}"
                        );
                        return;
                    }

                    if ($amount > $max) {
                        $validator->errors()->add('amount',
                            "Maximum INR payment amount is ₹{$max}"
                        );
                        return;
                    }

                    if (!$merchant->getPrimaryBankAccount()) {
                        $validator->errors()->add('currency',
                            'A verified bank account is required to accept INR payments'
                        );
                    }
                }

                // ── Minimum amount for native coins ───────────
                if ($isNative) {
                    $minKey = 'min_withdrawal_' . strtolower($currency);
                    $min    = SystemSetting::get($minKey, '0.001');
                    $amount = (string) $this->input('amount');

                    $decimals = match ($currency) {
                        'BNB', 'ETH' => 18,
                        'TRX'        => 6,
                        default      => 6,
                    };

                    if (bccomp($amount, $min, $decimals) < 0) {
                        $validator->errors()->add('amount',
                            "Minimum {$currency} payment amount is {$min}"
                        );
                        return;
                    }
                }

                // ── USDT: check main wallet ────────────────────
                if ($currency === 'USDT') {
                    if (!$merchant->getMainWalletForChain($chain)) {
                        $validator->errors()->add('chain',
                            "No wallet configured for {$chain}. Contact support."
                        );
                    }
                }

                // ── Native: check main wallet ──────────────────
                if ($isNative && $chain) {
                    if (!$merchant->getMainWalletForChain($chain)) {
                        $validator->errors()->add('chain',
                            "No wallet configured for {$chain}. Contact support."
                        );
                    }
                }

                // ── Order ID uniqueness ────────────────────────
                $exists = \App\Models\PaymentOrder::where('merchant_id', $merchant->id)
                    ->where('merchant_order_id', $this->input('order_id'))
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('order_id',
                        'An order with this order_id already exists'
                    );
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'currency' => strtoupper($this->input('currency', '')),
            'chain'    => strtoupper($this->input('chain', '')),
        ]);
    }
}