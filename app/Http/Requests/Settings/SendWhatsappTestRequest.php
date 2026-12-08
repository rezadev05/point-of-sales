<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class SendWhatsappTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Nomor bisa terkirim sebagai angka JSON (kolom no_telp
        // bigInteger); cast aman agar tidak gagal validasi string.
        if (is_numeric($this->input('target'))) {
            $this->merge(['target' => (string) (int) $this->input('target')]);
        }
    }

    public function rules(): array
    {
        return [
            'target' => 'required|string|max:32',
        ];
    }

    public function messages(): array
    {
        return [
            'target.required' => 'Nomor WhatsApp wajib diisi.',
            'target.string' => 'Nomor WhatsApp tidak valid. Isi nomor yang benar, contoh 0812xxxxxxx.',
            'target.max' => 'Nomor WhatsApp terlalu panjang. Isi nomor yang benar, contoh 0812xxxxxxx.',
        ];
    }
}
