<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Database\Seeder;

/**
 * Contoh produk komposit yang langsung jalan di POS:
 * Ayam Crispy Contoh (Rp13.000) + Es Teh Contoh (Rp3.000),
 * keduanya tanpa lacak stok, jadi paketnya tidak berlabel Habis.
 *
 * Idempoten: aman dijalankan berulang, tidak membuat duplikat.
 * Jalankan: php artisan db:seed --class=CompositeExampleSeeder --force
 */
class CompositeExampleSeeder extends Seeder
{
    public function run(): void
    {
        $category = Category::firstOrCreate(
            ['name' => 'Contoh'],
            ['image' => '', 'description' => 'Kategori contoh produk komposit.'],
        );

        $pcs = Unit::firstOrCreate(
            ['code' => 'PCS'],
            ['name' => 'Pieces', 'symbol' => 'pcs'],
        );

        $ayam = $this->product($category->id, [
            'sku' => 'CONTOH-AYAM-CRISPY',
            'barcode' => 'CONTOH-AYAM-CRISPY',
            'title' => 'Ayam Crispy Contoh',
            'description' => 'Komponen contoh paket komposit.',
            'buy_price' => 8000,
            'sell_price' => 13000,
            'is_composite' => false,
        ]);

        $esTeh = $this->product($category->id, [
            'sku' => 'CONTOH-ES-TEH',
            'barcode' => 'CONTOH-ES-TEH',
            'title' => 'Es Teh Contoh',
            'description' => 'Komponen contoh paket komposit.',
            'buy_price' => 1000,
            'sell_price' => 3000,
            'is_composite' => false,
        ]);

        $paket = $this->product($category->id, [
            'sku' => 'CONTOH-PAKET-AYAM-ES-TEH',
            'barcode' => 'CONTOH-PAKET-AYAM-ES-TEH',
            'title' => 'Contoh Paket Ayam + Es Teh',
            'description' => 'Contoh produk komposit: Ayam Crispy Contoh + Es Teh Contoh.',
            'buy_price' => 9000,
            // Harga turunan komponen: 13.000 + 3.000.
            'sell_price' => 16000,
            'is_composite' => true,
        ]);

        foreach ([$ayam, $esTeh, $paket] as $product) {
            $product->units()->syncWithoutDetaching([
                $pcs->id => [
                    'is_base' => true,
                    'conversion_factor' => 1,
                    'buy_price' => $product->buy_price,
                    'sell_price' => $product->sell_price,
                ],
            ]);
        }

        $paket->components()->syncWithoutDetaching([
            $ayam->id => ['qty' => 1],
            $esTeh->id => ['qty' => 1],
        ]);
    }

    private function product(int $categoryId, array $attributes): Product
    {
        return Product::updateOrCreate(
            ['sku' => $attributes['sku']],
            array_merge($attributes, [
                'category_id' => $categoryId,
                'image' => '',
                'stock' => 0,
                'tax_type' => 'exclusive',
                'tax_rate' => 0,
                'min_stock' => 0,
                'max_stock' => 0,
                'track_stock' => false,
            ]),
        );
    }
}
