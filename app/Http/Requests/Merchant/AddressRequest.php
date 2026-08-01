<?php
// app/Http/Requests/Merchant/AddressRequest.php

namespace App\Http\Requests\Merchant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'chain'        => ['required', 'in:BEP20,TRC20,ERC20'],
            'address'      => ['required', 'string', 'max:100'],
            'label'        => ['sometimes', 'nullable', 'string', 'max:100'],
            'password'     => ['required', 'string'],
            'two_fa_code'  => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'chain.required'       => 'Blockchain network is required',
            'chain.in'             => 'Network must be BEP20, TRC20 or ERC20',
            'address.required'     => 'Wallet address is required',
            'address.max'          => 'Wallet address is too long',
            'password.required'    => 'Your account password is required',
            'two_fa_code.required' => '2FA verification code is required',
            'two_fa_code.size'     => '2FA code must be exactly 6 digits',
            'two_fa_code.regex'    => '2FA code must contain only digits',
        ];
    }

    // ─── After Validation ─────────────────────────────────────

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $chain   = $this->input('chain');
                $address = $this->input('address');

                // Validate address format per chain
                if (!$this->isValidAddress($chain, $address)) {
                    $validator->errors()->add(
                        'address',
                        "Invalid {$chain} wallet address format"
                    );
                    return;
                }

                // Check for duplicate address
                $merchant = request()->attributes->get('merchant');
                $exists   = \App\Models\MerchantWithdrawalAddress::where('merchant_id', $merchant->id)
                    ->where('chain', $chain)
                    ->where('address', $address)
                    ->whereNull('deleted_at')
                    ->exists();

                if ($exists) {
                    $validator->errors()->add(
                        'address',
                        'This address is already added to your account'
                    );
                }
            },
        ];
    }

    // ─── Address Format Validation ────────────────────────────

    private function isValidAddress(string $chain, string $address): bool
    {
        return match ($chain) {
            'TRC20' => $this->isValidTronAddress($address),
            'BEP20' => $this->isValidEvmAddress($address),
            'ERC20' => $this->isValidEvmAddress($address),
            default => false,
        };
    }

    private function isValidTronAddress(string $address): bool
    {
        // TRON addresses start with 'T' and are 34 chars (Base58)
        return preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) === 1;
    }

    private function isValidEvmAddress(string $address): bool
    {
        // EVM addresses: 0x + 40 hex chars
        return preg_match('/^0x[a-fA-F0-9]{40}$/', $address) === 1;
    }
}