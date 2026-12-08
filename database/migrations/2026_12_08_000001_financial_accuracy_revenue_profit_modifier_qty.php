<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Akurasi keuangan pendapatan/profit:
 * - modifier punya modal (cost_delta) dan qty pada snapshot
 *   keranjang/detail transaksi/item dine-in;
 * - kolom transaksi kustom punya flag masuk_pendapatan/masuk_profit,
 *   di-snapshot ke transaction_adjustments (null = transaksi lama,
 *   perlakukan sebagai perilaku lama: masuk pendapatan);
 * - ongkir di-snapshot flag-nya ke transaksi (null = lama: masuk
 *   pendapatan, tidak masuk profit);
 * - profits dapat menaut ke baris detail dan jenisnya
 *   (line/adjustment/return) agar retur & hitung ulang akurat.
 *
 * Default flag kolom: penambah -> pendapatan ya, profit tidak;
 * pengurang -> pendapatan ya (mengurangi), profit ya (mengurangi).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('modifiers', 'cost_delta')) {
            Schema::table('modifiers', function (Blueprint $table) {
                $table->integer('cost_delta')->default(0);
            });
        }

        foreach (['cart_modifiers', 'transaction_detail_modifiers', 'dine_order_item_modifiers'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'qty')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedInteger('qty')->default(1);
                    $table->integer('cost_delta')->default(0);
                });
            }
        }

        if (! Schema::hasColumn('transaction_fields', 'masuk_pendapatan')) {
            Schema::table('transaction_fields', function (Blueprint $table) {
                $table->boolean('masuk_pendapatan')->default(true);
                $table->boolean('masuk_profit')->default(false);
            });

            // Kolom pengurang yang sudah ada: ikut mengurangi profit.
            DB::table('transaction_fields')
                ->where('type', 'subtract')
                ->update(['masuk_profit' => true]);
        }

        if (! Schema::hasColumn('transaction_adjustments', 'masuk_pendapatan')) {
            Schema::table('transaction_adjustments', function (Blueprint $table) {
                $table->boolean('masuk_pendapatan')->nullable();
                $table->boolean('masuk_profit')->nullable();
            });
        }

        if (! Schema::hasColumn('transactions', 'shipping_in_revenue')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->boolean('shipping_in_revenue')->nullable();
                $table->boolean('shipping_in_profit')->nullable();
            });
        }

        if (! Schema::hasColumn('transaction_details', 'unit_cost')) {
            Schema::table('transaction_details', function (Blueprint $table) {
                // Snapshot modal per satuan jual (termasuk konversi/komposit);
                // null = transaksi lama, pakai buy_price produk saat ini.
                $table->bigInteger('unit_cost')->nullable();
            });
        }

        if (! Schema::hasColumn('profits', 'kind')) {
            Schema::table('profits', function (Blueprint $table) {
                $table->foreignId('transaction_detail_id')->nullable()
                    ->constrained('transaction_details')->nullOnDelete();
                $table->string('kind', 20)->default('line');
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = collect([
            'settings-financial-flow-access',
            'settings-financial-flow-update',
        ])->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        foreach (['super-admin', 'manager'] as $roleName) {
            Role::where('name', $roleName)->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (Schema::hasColumn('transaction_details', 'unit_cost')) {
            Schema::table('transaction_details', function (Blueprint $table) {
                $table->dropColumn('unit_cost');
            });
        }

        if (Schema::hasColumn('profits', 'kind')) {
            Schema::table('profits', function (Blueprint $table) {
                $table->dropConstrainedForeignId('transaction_detail_id');
                $table->dropColumn('kind');
            });
        }

        if (Schema::hasColumn('transactions', 'shipping_in_revenue')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn(['shipping_in_revenue', 'shipping_in_profit']);
            });
        }

        if (Schema::hasColumn('transaction_adjustments', 'masuk_pendapatan')) {
            Schema::table('transaction_adjustments', function (Blueprint $table) {
                $table->dropColumn(['masuk_pendapatan', 'masuk_profit']);
            });
        }

        if (Schema::hasColumn('transaction_fields', 'masuk_pendapatan')) {
            Schema::table('transaction_fields', function (Blueprint $table) {
                $table->dropColumn(['masuk_pendapatan', 'masuk_profit']);
            });
        }

        foreach (['cart_modifiers', 'transaction_detail_modifiers', 'dine_order_item_modifiers'] as $tableName) {
            if (Schema::hasColumn($tableName, 'qty')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn(['qty', 'cost_delta']);
                });
            }
        }

        if (Schema::hasColumn('modifiers', 'cost_delta')) {
            Schema::table('modifiers', function (Blueprint $table) {
                $table->dropColumn('cost_delta');
            });
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')
                ->whereIn('name', [
                    'settings-financial-flow-access',
                    'settings-financial-flow-update',
                ])
                ->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
