<?php

namespace Database\Seeders;

use App\Models\TransactionField;
use Illuminate\Database\Seeder;

/**
 * Default kolom transaksi persis kemarin: Diskon (pengurangan) dan
 * Pajak (penambahan), keduanya Rp/% dan tampil di checkout.
 * Hanya diisi bila belum ada kolom sama sekali, supaya kolom yang
 * sudah dihapus admin tidak muncul lagi saat seed ulang.
 */
class TransactionFieldSeeder extends Seeder
{
    public function run(): void
    {
        if (TransactionField::query()->exists()) {
            return;
        }

        TransactionField::create([
            'name' => 'Diskon',
            'type' => TransactionField::TYPE_SUBTRACT,
            'value_mode' => TransactionField::MODE_BOTH,
            'is_visible' => true,
            'sort_order' => 1,
            'legacy_key' => 'discount',
        ]);

        TransactionField::create([
            'name' => 'Pajak',
            'type' => TransactionField::TYPE_ADD,
            'value_mode' => TransactionField::MODE_BOTH,
            'is_visible' => true,
            'sort_order' => 2,
            'legacy_key' => 'tax',
        ]);
    }
}
