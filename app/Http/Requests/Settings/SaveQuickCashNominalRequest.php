<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveQuickCashNominalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $nominal = $this->route('quickCashNominal');

        return [
            'amount' => [
                'required',
                'integer',
                'min:1',
                'max:1000000000',
                Rule::unique('quick_cash_nominals', 'amount')->ignore($nominal?->id),
            ],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.unique' => 'Nominal tersebut sudah ada.',
        ];
    }
}
