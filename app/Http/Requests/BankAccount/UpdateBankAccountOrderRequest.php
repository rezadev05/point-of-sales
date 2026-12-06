<?php

namespace App\Http\Requests\BankAccount;

use App\Models\BankAccount;
use App\Services\OutletAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateBankAccountOrderRequest extends FormRequest
{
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

        // Jalur web dashboard mengonfirmasi password lewat dialog di halaman
        // rekening bank, dikirim bersama urutan baru dalam satu request.
        // Jalur API tetap memakai api_step_up, jadi tidak meminta
        // current_password.
        if ($this->routeIs('settings.bank-accounts.order')) {
            $rules['current_password'] = ['required', 'current_password'];
        }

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
        return [
            'current_password.required' => 'Password konfirmasi wajib diisi.',
            'current_password.current_password' => 'Password yang dimasukkan salah.',
        ];
    }

    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        if ($key === null) {
            // Password konfirmasi tidak pernah diteruskan ke penyimpanan/audit.
            unset($validated['current_password']);
        }

        return $validated;
    }
}
