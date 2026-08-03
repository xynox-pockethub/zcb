<?php
// app/Http/Requests/Merchant/WithdrawalRequest.php

namespace App\Http\Requests\Merchant;

use App\Models\MerchantWithdrawalAddress;
use App\Models\MerchantBankAccount;
use App\Models\MerchantSettlementWallet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class WithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $currency = strtoupper($this->input('currency', 'USDT'));

        $rules = [
            'currency'    => ['required', 'in:USDT,INR,BNB,TRX,ETH'],
            'amount'      => ['required', 'numeric', 'gt:0'],
            'two_fa_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];

        if (in_array($currency, ['USDT', 'BNB', 'TRX', 'ETH'], true)) {
            $rules['chain']                 = ['required', 'in:BEP20,TRC20,ERC20'];
            $rules['withdrawal_address_id'] = [
                'required',
                'integer',
                'exists:merchant_withdrawal_addresses,id',
            ];
        }

        if ($currency === 'INR') {
            $rules['bank_account_id'] = [
                'required',
                'integer',
                'exists:merchant_bank_accounts,id',
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'currency.required'              => 'Currency is required',
            'currency.in'                    => 'Currency must be USDT, INR, BNB, TRX, or ETH',
            'amount.required'                => 'Withdrawal amount is required',
            'amount.numeric'                 => 'Amount must be a valid number',
            'amount.gt'                      => 'Amount must be greater than zero',
            'two_fa_code.required'           => '2FA verification code is required',
            'two_fa_code.size'               => '2FA code must be exactly 6 digits',
            'two_fa_code.regex'              => '2FA code must contain only digits',
            'chain.required'                 => 'Blockchain network is required for USDT withdrawal',
            'chain.in'                       => 'Network must be BEP20, TRC20 or ERC20',
            'withdrawal_address_id.required' => 'Withdrawal address is required',
            'withdrawal_address_id.exists'   => 'Selected withdrawal address not found',
            'bank_account_id.required'       => 'Bank account is required for INR withdrawal',
            'bank_account_id.exists'         => 'Selected bank account not found',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $merchant = request()->attributes->get('merchant');
                $currency = strtoupper($this->input('currency'));
                // Keep amount as string to preserve precision; MoneyService will be used for comparisons.
                $amount   = (string) $this->input('amount');

                // Payout limit check
                $settings = $merchant->payoutSettings;
                [$valid, $error] = $settings->isWithinLimits($currency, $amount);

                if (!$valid) {
                    $validator->errors()->add('amount', $error);
                    return;
                }

                // Balance check
                $wallet = MerchantSettlementWallet::where('merchant_id', $merchant->id)->first();

                if (!$wallet || !$wallet->hasAvailableBalance($currency, $amount)) {
                    $validator->errors()->add(
                        'amount',
                        "Insufficient {$currency} balance. " .
                        "Available: " . ($wallet?->getAvailable($currency) ?? '0')
                    );
                    return;
                }

                // On-chain withdrawals: validate the saved withdrawal address.
                if (in_array($currency, ['USDT', 'BNB', 'TRX', 'ETH'], true)) {
                    $address = MerchantWithdrawalAddress::where('id', $this->input('withdrawal_address_id'))
                        ->where('merchant_id', $merchant->id)
                        ->first();

                    if (!$address) {
                        $validator->errors()->add(
                            'withdrawal_address_id',
                            'Address does not belong to your account'
                        );
                        return;
                    }

                    if (!$address->is_verified) {
                        $validator->errors()->add(
                            'withdrawal_address_id',
                            'Address is pending admin verification'
                        );
                        return;
                    }

                    if ($address->coolingHoursRemaining() > 0) {
                        $hours = $address->coolingHoursRemaining();
                        $validator->errors()->add(
                            'withdrawal_address_id',
                            "Address cooling period active. Available in {$hours} hours"
                        );
                        return;
                    }

                    if ($address->chain !== $this->input('chain')) {
                        $validator->errors()->add(
                            'chain',
                            "Chain mismatch: address is {$address->chain}, you selected {$this->input('chain')}"
                        );
                    }
                }

                // INR: validate bank account (both merchant types)
                if ($currency === 'INR') {
                    $bankAccount = MerchantBankAccount::where('id', $this->input('bank_account_id'))
                        ->where('merchant_id', $merchant->id)
                        ->where('is_verified', true)
                        ->where('is_active', true)
                        ->first();

                    if (!$bankAccount) {
                        $validator->errors()->add(
                            'bank_account_id',
                            'Bank account not found, not verified, or not active. ' .
                            'Please add and verify a bank account first.'
                        );
                    }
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