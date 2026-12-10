<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Guard per kolom agar migrasi bisa dilanjutkan bila percobaan
        // sebelumnya gagal di tengah (DDL MySQL commit implisit).
        Schema::table('sales_return_items', function (Blueprint $table) {
            // Retur lama (sebelum fitur ini) tidak memilih modifier:
            // nominalnya proporsional seluruh baris. Penanda ini
            // membedakannya dari retur baru yang memilih modifier
            // secara eksplisit (termasuk memilih nol modifier).
            if (! Schema::hasColumn('sales_return_items', 'has_modifier_selection')) {
                $table->boolean('has_modifier_selection')->default(false);
            }
            if (! Schema::hasColumn('sales_return_items', 'product_subtotal')) {
                $table->bigInteger('product_subtotal')->default(0);
            }
            if (! Schema::hasColumn('sales_return_items', 'modifier_subtotal')) {
                $table->bigInteger('modifier_subtotal')->default(0);
            }
            if (! Schema::hasColumn('sales_return_items', 'tax_amount')) {
                $table->bigInteger('tax_amount')->default(0);
            }
            if (! Schema::hasColumn('sales_return_items', 'profit_reversal')) {
                $table->bigInteger('profit_reversal')->nullable();
            }
        });

        if (! Schema::hasTable('sales_return_item_modifiers')) {
            Schema::create('sales_return_item_modifiers', function (Blueprint $table) {
                $table->id();
                // Nama constraint eksplisit pendek: nama bawaan untuk
                // transaction_detail_modifier_id melebihi batas 64
                // karakter identifier MySQL.
                $table->foreignId('sales_return_item_id')
                    ->constrained(indexName: 'srim_sales_return_item_fk')
                    ->cascadeOnDelete();
                $table->foreignId('transaction_detail_modifier_id')->nullable()
                    ->constrained(indexName: 'srim_tdm_fk')
                    ->nullOnDelete();
                $table->foreignId('modifier_id')->nullable()
                    ->constrained(indexName: 'srim_modifier_fk')
                    ->nullOnDelete();
                $table->string('group_name')->nullable();
                $table->string('name');
                $table->integer('price_delta')->default(0);
                $table->integer('cost_delta')->default(0);
                $table->integer('qty_sold')->default(0);
                // Desimal agar sisa implisit retur lama (proporsional qty
                // produk) tetap tercatat tepat; pilihan kasir selalu bulat.
                $table->decimal('qty_returned_before', 10, 4)->default(0);
                $table->decimal('qty_return', 10, 4)->default(0);
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('tax_amount')->default(0);
                $table->bigInteger('profit_reversal')->nullable();
                $table->timestamps();
            });
        } else {
            // Tabel sudah terbentuk dari percobaan migrasi yang gagal di
            // foreign key bernama terlalu panjang: lengkapi FK yang belum
            // ada dengan nama pendek.
            $existingColumns = collect(Schema::getForeignKeys('sales_return_item_modifiers'))
                ->flatMap(fn (array $foreignKey) => $foreignKey['columns'])
                ->all();

            Schema::table('sales_return_item_modifiers', function (Blueprint $table) use ($existingColumns) {
                if (! in_array('sales_return_item_id', $existingColumns, true)) {
                    $table->foreign('sales_return_item_id', 'srim_sales_return_item_fk')
                        ->references('id')->on('sales_return_items')->cascadeOnDelete();
                }
                if (! in_array('transaction_detail_modifier_id', $existingColumns, true)) {
                    $table->foreign('transaction_detail_modifier_id', 'srim_tdm_fk')
                        ->references('id')->on('transaction_detail_modifiers')->nullOnDelete();
                }
                if (! in_array('modifier_id', $existingColumns, true)) {
                    $table->foreign('modifier_id', 'srim_modifier_fk')
                        ->references('id')->on('modifiers')->nullOnDelete();
                }
            });
        }

        // Retur lama: seluruh subtotal dianggap komponen baris lama dan
        // pembalikan profitnya diambil dari baris profits kind=return
        // yang sudah tercatat, dialokasikan proporsional subtotal per
        // detail agar laporan margin neto tidak berubah.
        DB::table('sales_return_items')
            ->where('has_modifier_selection', false)
            ->where('product_subtotal', 0)
            ->update([
                'product_subtotal' => DB::raw('subtotal'),
            ]);

        $completedItems = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.status', 'completed')
            ->where('sri.has_modifier_selection', false)
            ->orderBy('sri.id')
            ->get(['sri.id', 'sri.transaction_detail_id', 'sri.subtotal']);

        foreach ($completedItems->groupBy('transaction_detail_id') as $detailId => $items) {
            $totalReversal = (int) -DB::table('profits')
                ->where('transaction_detail_id', $detailId)
                ->where('kind', 'return')
                ->sum('total');
            $subtotalSum = max(1, (int) $items->sum('subtotal'));
            $cumulativeSubtotal = 0;
            $cumulativeAllocated = 0;

            foreach ($items as $item) {
                $cumulativeSubtotal += (int) $item->subtotal;
                $target = (int) round($totalReversal * $cumulativeSubtotal / $subtotalSum);
                DB::table('sales_return_items')->where('id', $item->id)->update([
                    'profit_reversal' => $target - $cumulativeAllocated,
                ]);
                $cumulativeAllocated = $target;
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_return_item_modifiers');
        Schema::table('sales_return_items', function (Blueprint $table) {
            $columns = array_values(array_filter(
                [
                    'has_modifier_selection',
                    'product_subtotal',
                    'modifier_subtotal',
                    'tax_amount',
                    'profit_reversal',
                ],
                fn (string $column) => Schema::hasColumn('sales_return_items', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
