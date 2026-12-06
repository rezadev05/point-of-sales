<?php

namespace App\Http\Requests\BankAccount;

use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use App\Models\BankAccount;
use App\Services\OutletAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateBankAccountOrderRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'order' => ['required', 'array'],
            'order.*' => ['integer', 'distinct', 'exists:bank_accounts,id'],
        ];

        $rules = [...$rules, ...$this->currentPasswordRules(['settings.bank-accounts.order'])];

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->hasAny(['order', 'order.*'])) {
                return;
            }

            $order = array_map('intval', (array) $this->input('order', []));
            $outlet = app(OutletAccessService::class)->activeOutlet($this);
            $expectedIds = BankAccount::forOutlet($outlet)->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $sortedOrder = $order;
            $sortedExpected = $expectedIds;
            sort($sortedOrder);
            sort($sortedExpected);

            // Urutan harus memuat tepat seluruh rekening outlet aktif:
            // tidak boleh kurang, berlebih, atau berisi id outlet lain.
            if ($sortedOrder !== $sortedExpected) {
                $validator->errors()->add(
                    'order',
                    'Urutan rekening tidak lengkap atau berisi rekening di luar outlet aktif.'
                );
            }
        });
    }

    public function messages(): array
    {
        return $this->currentPasswordMessages();
    }

}
