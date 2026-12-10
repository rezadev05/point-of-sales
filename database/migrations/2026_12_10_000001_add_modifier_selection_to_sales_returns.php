<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            // Retur lama (sebelum fitur ini) tidak memilih modifier:
            // nominalnya proporsional seluruh baris. Penanda ini
            // membedakannya dari retur baru yang memilih modifier
            // secara eksplisit (termasuk memilih nol modifier).
            $table->boolean('has_modifier_selection')->default(false);
            $table->bigInteger('product_subtotal')->default(0);
            $table->bigInteger('modifier_subtotal')->default(0);
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('profit_reversal')->nullable();
        });

        Schema::create('sales_return_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_detail_modifier_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('modifier_id')->nullable()->constrained()->nullOnDelete();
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

        // Retur lama: seluruh subtotal dianggap komponen baris lama dan
        // pembalikan profitnya diambil dari baris profits kind=return
        // yang sudah tercatat, dialokasikan proporsional subtotal per
        // detail agar laporan margin neto tidak berubah.
        DB::table('sales_return_items')->update([
            'product_subtotal' => DB::raw('subtotal'),
        ]);

        $completedItems = DB::table('sales_return_items as sri')
            ->join('sales_returns as sr', 'sr.id', '=', 'sri.sales_return_id')
            ->where('sr.status', 'completed')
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
            $table->dropColumn([
                'has_modifier_selection',
                'product_subtotal',
                'modifier_subtotal',
                'tax_amount',
                'profit_reversal',
            ]);
        });
    }
};
