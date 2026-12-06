<?php

namespace Database\Seeders;

use App\Models\QuickCashNominal;
use Illuminate\Database\Seeder;

class QuickCashNominalSeeder extends Seeder
{
    /**
     * Seed nominal cepat bawaan hanya bila tabel masih kosong,
     * agar pilihan admin yang sudah diubah tidak ditimpa.
     */
    public function run(): void
    {
        if (QuickCashNominal::query()->exists()) {
            return;
        }

        foreach (QuickCashNominal::DEFAULT_AMOUNTS as $index => $amount) {
            QuickCashNominal::create([
                'amount' => $amount,
                'sort_order' => $index + 1,
                'is_active' => true,
            ]);
        }
    }
}
