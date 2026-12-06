<?php

namespace App\Http\Requests\PaymentSetting;

use App\Models\PaymentSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'default_gateway' => [
                'required',
                Rule::in(['cash', PaymentSetting::GATEWAY_BANK_TRANSFER, PaymentSetting::GATEWAY_QRIS, PaymentSetting::GATEWAY_MIDTRANS, PaymentSetting::GATEWAY_XENDIT]),
            ],
            'bank_transfer_enabled' => ['boolean'],
            'qris_enabled' => ['boolean'],
            'qris_string' => ['nullable', 'string', 'max:1000'],
            'midtrans_enabled' => ['boolean'],
            'midtrans_server_key' => ['nullable', 'string'],
            'midtrans_client_key' => ['nullable', 'string'],
            'midtrans_production' => ['boolean'],
            'xendit_enabled' => ['boolean'],
            'xendit_secret_key' => ['nullable', 'string'],
            'xendit_public_key' => ['nullable', 'string'],
            'xendit_callback_token' => ['nullable', 'string', 'max:255'],
            'xendit_production' => ['boolean'],
        ];

        // Jalur web dashboard mengonfirmasi password lewat dialog di halaman
        // payments, dikirim bersama konfigurasi dalam satu request. Jalur API
        // tetap memakai api_step_up, jadi tidak meminta current_password.
        if ($this->routeIs('settings.payments.update')) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        return $rules;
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
