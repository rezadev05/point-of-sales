<?php

namespace App\Http\Requests\Pos;

use Illuminate\Foundation\Http\FormRequest;

class AddToCartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'modifier_ids' => ['nullable', 'array'],
            'modifier_ids.*' => ['integer'],
            'modifiers' => ['nullable', 'array'],
            'modifiers.*.id' => ['required_with:modifiers', 'integer'],
            'modifiers.*.qty' => ['nullable', 'integer', 'min:1', 'max:99'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
