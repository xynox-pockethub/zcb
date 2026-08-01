<?php
// app/Http/Requests/Merchant/RegisterRequest.php
// Phone made optional

namespace App\Http\Requests\Merchant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_type'  => ['required', 'in:inr,usdt'],
            'business_name' => ['required', 'string', 'min:2', 'max:255'],
            'email'         => [
                'required',
                'email:rfc,dns',
                'max:255',
                'unique:merchants,email',
            ],
            'phone'         => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
            ],
            'password'      => [
                'required',
                'confirmed',
                Password::min(8)
                    ->letters()
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ],
            'country'       => ['sometimes', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'account_type.required'  => 'Please select an account type',
            'account_type.in'        => 'Account type must be INR or USDT',
            'business_name.required' => 'Business name is required',
            'business_name.min'      => 'Business name must be at least 2 characters',
            'email.required'         => 'Email address is required',
            'email.email'            => 'Please enter a valid email address',
            'email.unique'           => 'This email is already registered',
            'password.required'      => 'Password is required',
            'password.confirmed'     => 'Passwords do not match',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim($this->email ?? '')),
        ]);
    }
}