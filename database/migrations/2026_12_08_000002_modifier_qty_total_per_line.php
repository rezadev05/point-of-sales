<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Qty modifier adalah jumlah total per baris, bukan per satuan produk.
 * dine_order_items.price kembali menjadi harga satuan produk saja dan
 * total delta modifier (delta x qty modifier) disimpan di
 * modifier_total, sehingga total baris = price x qty + modifier_total.
 *
 * Item dine yang sudah ada (bill terbuka / pesanan tamu belum dibayar)
 * dikonversi dari semantik lama: price lama = harga satuan produk +
 * total delta modifier, jadi price baru = price lama - total delta.
 * Transaksi yang sudah dibayar tidak disentuh (details.price adalah
 * total baris dan snapshot modifier-nya tetap).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dine_order_items', function (Blueprint $table) {
            $table->integer('modifier_total')->default(0)->after('price');
        });

        if (! Schema::hasTable('dine_order_item_modifiers')) {
            return;
        }

        DB::table('dine_order_items')
            ->orderBy('id')
            ->chunkById(200, function ($items) {
                foreach ($items as $item) {
                    $modifierTotal = (int) DB::table('dine_order_item_modifiers')
                        ->where('dine_order_item_id', $item->id)
                        ->sum(DB::raw('price_delta * COALESCE(qty, 1)'));

                    if ($modifierTotal === 0) {
                        continue;
                    }

                    DB::table('dine_order_items')
                        ->where('id', $item->id)
                        ->update([
                            'price' => (int) $item->price - $modifierTotal,
                            'modifier_total' => $modifierTotal,
                        ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('dine_order_item_modifiers')) {
            DB::table('dine_order_items')
                ->where('modifier_total', '!=', 0)
                ->orderBy('id')
                ->chunkById(200, function ($items) {
                    foreach ($items as $item) {
                        DB::table('dine_order_items')
                            ->where('id', $item->id)
                            ->update(['price' => (int) $item->price + (int) $item->modifier_total]);
                    }
                });
        }

        Schema::table('dine_order_items', function (Blueprint $table) {
            $table->dropColumn('modifier_total');
        });
    }
};
