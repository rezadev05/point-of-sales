<?php

namespace App\Http\Requests\BankAccount;

use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use Illuminate\Foundation\Http\FormRequest;

class StoreBankAccountRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->hasFile('logo')) {
            $this->request->remove('logo');
        }
    }

    public function rules(): array
    {
        return [
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_name' => ['required', 'string', 'max:100'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,svg', 'max:1024'],
            'is_active' => ['nullable', 'boolean'],
            ...$this->currentPasswordRules(['settings.bank-accounts.store']),
        ];
    }

    public function messages(): array
    {
        return $this->currentPasswordMessages();
    }
}
