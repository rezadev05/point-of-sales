<?php

namespace App\Http\Requests\SalesReturn;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSalesReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'return_type' => ['required', 'in:refund_cash,store_credit'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.transaction_detail_id' => ['required', 'integer', 'exists:transaction_details,id'],
            'items.*.qty_return' => ['nullable', 'integer', 'min:0'],
            'items.*.return_reason' => ['nullable', 'string', 'max:255'],
            'items.*.restock_to_inventory' => ['nullable', 'boolean'],
            'items.*.modifiers' => ['nullable', 'array'],
            'items.*.modifiers.*.transaction_detail_modifier_id' => ['required', 'integer', 'exists:transaction_detail_modifiers,id'],
            'items.*.modifiers.*.qty_return' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.qty_return.min' => 'Qty retur produk tidak boleh negatif.',
            'items.*.modifiers.*.qty_return.min' => 'Qty retur modifier tidak boleh negatif.',
            'items.*.modifiers.*.transaction_detail_modifier_id.exists' => 'Modifier retur tidak ditemukan pada transaksi asal.',
        ];
    }
}
