<?php

namespace App\Http\Requests\CustomerVoucher;

use App\Models\CustomerVoucher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SaveCustomerVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        $customerVoucher = $this->route('customerVoucher') ?? $this->route('customer_voucher');

        if (! $customerVoucher) {
            return true;
        }

        if (! $customerVoucher instanceof CustomerVoucher) {
            $customerVoucher = CustomerVoucher::query()->find($customerVoucher);
        }

        abort_if(! $customerVoucher, 404);
        abort_unless(Gate::forUser($this->user())->allows('view', $customerVoucher), 404);

        return true;
    }

    public function rules(): array
    {
        $voucher = $this->route('customerVoucher') ?? $this->route('customer_voucher');

        // Kompatibilitas API lama: member_scope tidak dikirim = terkunci
        // satu member (specific_member), persis perilaku sebelumnya.
        $memberScope = $this->input('member_scope') ?: CustomerVoucher::SCOPE_SPECIFIC_MEMBER;
        $isAnyMember = $memberScope === CustomerVoucher::SCOPE_ANY_MEMBER;

        return [
            'member_scope' => ['nullable', Rule::in([
                CustomerVoucher::SCOPE_SPECIFIC_MEMBER,
                CustomerVoucher::SCOPE_ANY_MEMBER,
            ])],
            // Terkunci: pelanggan wajib. Semua member: pelanggan harus
            // kosong agar tidak ambigu siapa pemilik vouchernya.
            'customer_id' => $isAnyMember
                ? ['nullable', 'prohibited']
                : ['required', 'integer', 'exists:customers,id'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('customer_vouchers', 'code')->ignore($voucher?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'discount_type' => ['required', Rule::in([
                CustomerVoucher::TYPE_FIXED_AMOUNT,
                CustomerVoucher::TYPE_PERCENTAGE,
            ])],
            'discount_value' => ['required', 'numeric', 'min:0.01'],
            'minimum_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'member_scope.in' => 'Cakupan member voucher tidak valid.',
            'customer_id.required' => 'Pelanggan wajib dipilih untuk voucher yang terkunci satu member.',
            'customer_id.exists' => 'Pelanggan yang dipilih tidak ditemukan.',
            'customer_id.prohibited' => 'Pelanggan harus dikosongkan untuk voucher yang bisa digunakan member siapapun.',
        ];
    }

    public function passedValidation(): void
    {
        $validated = parent::validated();

        if (
            $validated['discount_type'] === CustomerVoucher::TYPE_PERCENTAGE
            && (float) $validated['discount_value'] > 100
        ) {
            Validator::make($this->all(), [
                'discount_value' => ['max:100'],
            ])->validate();
        }
    }

    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        if ($key !== null) {
            return $validated;
        }

        $validated['member_scope'] = ($validated['member_scope'] ?? null)
            ?: CustomerVoucher::SCOPE_SPECIFIC_MEMBER;
        $validated['customer_id'] = $validated['member_scope'] === CustomerVoucher::SCOPE_ANY_MEMBER
            ? null
            : (int) $validated['customer_id'];
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['minimum_order'] = max(0, (int) ($validated['minimum_order'] ?? 0));

        return $validated;
    }
}
