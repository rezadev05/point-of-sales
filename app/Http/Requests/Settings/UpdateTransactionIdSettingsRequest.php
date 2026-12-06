<?php

namespace App\Http\Requests\Settings;

use App\Support\TransactionId;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTransactionIdSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('transaction_id_prefix')) {
            $this->merge([
                'transaction_id_prefix' => TransactionId::normalize(
                    is_string($this->input('transaction_id_prefix'))
                        ? $this->input('transaction_id_prefix')
                        : null
                ) ?: null,
            ]);
        }
    }

    public function rules(): array
    {
        return [
            // Kosong = kembali ke prefix bawaan TRX.
            'transaction_id_prefix' => [
                'nullable',
                'string',
                'max:12',
                'regex:'.TransactionId::PREFIX_PATTERN,
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'transaction_id_prefix.regex' => 'Prefix hanya boleh huruf/angka di awal, lalu huruf/angka/-/_ (maks 12 karakter).',
        ];
    }
}
