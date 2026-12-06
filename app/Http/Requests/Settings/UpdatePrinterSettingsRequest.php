<?php

namespace App\Http\Requests\Settings;

use App\Services\ReceiptDisplayService;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePrinterSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'printer_auto_print' => ['boolean'],
            'printer_paper_size' => ['required', 'in:80mm,58mm'],
            // Header struk sepenuhnya dari identitas toko; tidak ada teks header bebas.
            'receipt_footer_text' => ['nullable', 'string', 'max:255'],
        ];

        foreach (array_keys(ReceiptDisplayService::TOGGLES) as $toggle) {
            $rules[$toggle] = ['boolean'];
        }

        return $rules;
    }
}
