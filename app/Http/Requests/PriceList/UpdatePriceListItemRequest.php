<?php

namespace App\Http\Requests\PriceList;

use App\Http\Requests\Concerns\ConfirmsCurrentPassword;
use App\Models\PriceList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdatePriceListItemRequest extends FormRequest
{
    use ConfirmsCurrentPassword;

    public function authorize(): bool
    {
        $priceList = $this->route('priceList') ?? $this->route('price_list');

        if (! $priceList) {
            return true;
        }

        if (! $priceList instanceof PriceList) {
            $priceList = PriceList::query()->find($priceList);
        }

        abort_if(! $priceList, 404);
        abort_unless(Gate::forUser($this->user())->allows('view', $priceList), 404);

        return true;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'exists:products,id'],
            'price' => ['required', 'numeric', 'min:0'],
            ...$this->currentPasswordRules(['price-lists.items.update']),
        ];
    }

    public function messages(): array
    {
        return $this->currentPasswordMessages();
    }
}
