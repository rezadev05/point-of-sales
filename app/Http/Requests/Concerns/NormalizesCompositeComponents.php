<?php

namespace App\Http\Requests\Concerns;

trait NormalizesCompositeComponents
{
    /**
     * Qty komponen disimpan sebagai decimal(15,4), jadi saat edit produk
     * komposit form mengirim kembali nilai seperti "1.0000" (string).
     * Aturan validasi integer menolaknya ("must be an integer") padahal
     * nilainya bulat. Normalisasi qty yang bernilai bulat ("1", "1.0",
     * "1.0000", 1.0) menjadi int sebelum validasi; desimal non-bulat
     * (2.5) dan non-angka dibiarkan supaya tetap ditolak aturan
     * integer dengan pesan berbahasa Indonesia.
     */
    protected function prepareForValidation(): void
    {
        $components = $this->input('components');

        if (! is_array($components)) {
            return;
        }

        $this->merge([
            'components' => collect($components)->map(function ($component) {
                if (! is_array($component) || ! array_key_exists('qty', $component)) {
                    return $component;
                }

                $qty = $component['qty'];

                if (is_numeric($qty) && (float) $qty == (int) $qty) {
                    $component['qty'] = (int) $qty;
                }

                return $component;
            })->all(),
        ]);
    }

    public function componentMessages(): array
    {
        return [
            'components.required' => 'Produk komposit harus memiliki minimal satu komponen.',
            'components.min' => 'Produk komposit harus memiliki minimal satu komponen.',
            'components.*.component_product_id.required' => 'Produk komponen wajib dipilih.',
            'components.*.component_product_id.integer' => 'Produk komponen tidak valid.',
            'components.*.component_product_id.exists' => 'Produk komponen yang dipilih tidak ditemukan.',
            'components.*.qty.required' => 'Jumlah komponen wajib diisi.',
            'components.*.qty.integer' => 'Jumlah komponen harus berupa bilangan bulat.',
            'components.*.qty.min' => 'Jumlah komponen minimal 1.',
        ];
    }
}
