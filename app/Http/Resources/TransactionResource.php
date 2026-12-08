<?php

namespace App\Http\Resources;

use App\Support\Timezone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice' => $this->invoice,
            'cashier' => $this->whenLoaded('cashier', fn () => [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => [
                'id' => $this->warehouse->id,
                'name' => $this->warehouse->name,
            ]),
            'subtotal' => (float) $this->subtotal,
            'discount' => (float) $this->discount,
            'shipping_cost' => (float) $this->shipping_cost,
            'custom_reducing_total' => (float) ($this->custom_reducing_total ?? 0),
            'custom_additive_total' => (float) ($this->custom_additive_total ?? 0),
            'tax_rate' => (float) $this->tax_rate,
            'tax_total' => (float) $this->tax_total,
            'tax_exclusive_total' => (float) ($this->tax_exclusive_total ?? $this->tax_total),
            'tax_inclusive_total' => (float) ($this->tax_inclusive_total ?? 0),
            'loyalty_discount_total' => (float) $this->loyalty_discount_total,
            'customer_voucher_discount' => (float) $this->customer_voucher_discount,
            'grand_total' => (float) $this->grand_total,
            'cash' => (float) $this->cash,
            'change' => (float) $this->change,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status?->value,
            'payment_reference' => $this->payment_reference,
            'payment_url' => $this->payment_url,
            'qr_string' => $this->qr_string,
            'tenders' => $this->whenLoaded('tenders', fn () => TransactionTenderResource::collection($this->tenders)),
            'adjustments' => $this->whenLoaded('adjustments', fn () => $this->adjustments->map(fn ($a) => [
                'id' => $a->id,
                'field_name' => $a->field_name,
                'field_type' => $a->field_type,
                'value_mode' => $a->value_mode,
                'input_value' => (float) $a->input_value,
                'amount' => (float) $a->amount,
                'sort_order' => (int) $a->sort_order,
                'legacy_key' => $a->legacy_key,
            ])),
            'discount_approval_status' => $this->discount_approval_status,
            'created_at' => optional($this->created_at)->toISOString(),
            // Waktu tampilan di zona terpilih admin; created_at ISO
            // di atas tetap instant asli untuk klien API.
            'timezone' => Timezone::current(),
            'created_at_local' => Timezone::format($this->created_at, 'Y-m-d H:i:s'),
            'details' => $this->whenLoaded('details', fn () => $this->details->map(fn ($d) => [
                'id' => $d->id,
                'product_id' => $d->product_id,
                'product_name' => $d->product?->title,
                'qty' => (float) $d->qty,
                'base_unit_price' => (float) $d->base_unit_price,
                'unit_price' => (float) $d->unit_price,
                'price' => (float) $d->price,
                'discount_total' => (float) $d->discount_total,
                'pricing_rule_name' => $d->pricing_rule_name,
                'pricing_rule_kind' => $d->pricing_rule_kind,
                'pricing_group_label' => $d->pricing_group_label,
                'note' => $d->note,
                // Modifier/add-on snapshot; kosong bila relasi tidak dimuat.
                'modifiers' => $d->relationLoaded('modifiers')
                    ? $d->modifiers->map(fn ($m) => [
                        'id' => $m->id,
                        'name' => $m->name,
                        'group_name' => $m->group_name,
                        'price_delta' => (int) $m->price_delta,
                        'qty' => max(1, (int) ($m->qty ?? 1)),
                    ])->values()
                    : [],
            ])),
        ];
    }
}
