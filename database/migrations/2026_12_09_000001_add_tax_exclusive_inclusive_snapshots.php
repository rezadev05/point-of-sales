<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot PPN exclusive/inclusive.
 *
 * transactions.tax_total tetap total seluruh PPN (exclusive +
 * inclusive + pajak ongkir). tax_exclusive_total adalah porsi yang
 * ditambahkan ke grand total (termasuk pajak ongkir),
 * tax_inclusive_total porsi yang sudah termasuk harga produk.
 * Keduanya nullable: transaksi lama tidak punya rincian ini dan
 * ditampilkan memakai tax_total seperti sebelumnya.
 *
 * transaction_details menyimpan snapshot tipe/tarif/nominal PPN per
 * baris agar profit inclusive (dari nilai bersih tanpa PPN), margin
 * SQL, retur, dan profit:recalculate konsisten walau tarif produk
 * berubah kemudian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transactions', 'tax_exclusive_total')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->integer('tax_exclusive_total')->nullable();
                $table->integer('tax_inclusive_total')->nullable();
            });
        }

        if (! Schema::hasColumn('transaction_details', 'tax_type')) {
            Schema::table('transaction_details', function (Blueprint $table) {
                $table->string('tax_type')->nullable();
                $table->decimal('tax_rate', 5, 2)->nullable();
                $table->integer('tax_amount')->default(0);
            });
        }

        if (! Schema::hasColumn('dine_bills', 'tax_exclusive_total')) {
            Schema::table('dine_bills', function (Blueprint $table) {
                $table->integer('tax_exclusive_total')->nullable();
                $table->integer('tax_inclusive_total')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('transactions', 'tax_exclusive_total')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn(['tax_exclusive_total', 'tax_inclusive_total']);
            });
        }

        if (Schema::hasColumn('transaction_details', 'tax_type')) {
            Schema::table('transaction_details', function (Blueprint $table) {
                $table->dropColumn(['tax_type', 'tax_rate', 'tax_amount']);
            });
        }

        if (Schema::hasColumn('dine_bills', 'tax_exclusive_total')) {
            Schema::table('dine_bills', function (Blueprint $table) {
                $table->dropColumn(['tax_exclusive_total', 'tax_inclusive_total']);
            });
        }
    }
};
