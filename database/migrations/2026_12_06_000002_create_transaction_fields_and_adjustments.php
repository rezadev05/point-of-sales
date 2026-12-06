<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kolom transaksi custom (persis fitur kemarin di POS lama):
 * admin-managed checkout columns (add/subtract, Rp/%/both, show/hide,
 * sortable) with per-transaction snapshots.
 *
 * Default Diskon (subtract) + Pajak (add) are seeded visible like the old
 * POS. They are additional columns next to the existing manual discount
 * and automatic PPN: amounts live in custom_reducing_total /
 * custom_additive_total + transaction_adjustments snapshots and are never
 * folded into transactions.discount / tax_total, so nothing double-counts.
 *
 * Safe on fresh install and on the existing demo database (plain migrate).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transaction_fields')) {
            Schema::create('transaction_fields', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100);
                $table->enum('type', ['add', 'subtract']);
                $table->enum('value_mode', ['nominal', 'percent', 'both'])->default('both');
                $table->boolean('is_visible')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->string('legacy_key', 32)->nullable()->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('transaction_adjustments')) {
            Schema::create('transaction_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
                $table->foreignId('transaction_field_id')->nullable()
                    ->constrained('transaction_fields')->nullOnDelete();
                $table->string('field_name', 100);
                $table->enum('field_type', ['add', 'subtract']);
                $table->enum('value_mode', ['nominal', 'percent']);
                $table->decimal('input_value', 15, 2)->default(0);
                $table->bigInteger('amount')->default(0);
                $table->unsignedInteger('sort_order')->default(0);
                $table->string('legacy_key', 32)->nullable();
                $table->timestamps();
                $table->index(['transaction_id', 'sort_order']);
            });
        }

        if (! Schema::hasColumn('transactions', 'custom_reducing_total')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->bigInteger('custom_reducing_total')->default(0);
                $table->bigInteger('custom_additive_total')->default(0);
            });
        }

        // Default awal persis kemarin; hanya bila belum ada kolom sama sekali
        // supaya kolom yang sudah dihapus admin tidak muncul lagi.
        if (DB::table('transaction_fields')->count() === 0) {
            $now = now();
            DB::table('transaction_fields')->insert([
                [
                    'name' => 'Diskon',
                    'type' => 'subtract',
                    'value_mode' => 'both',
                    'is_visible' => true,
                    'sort_order' => 1,
                    'legacy_key' => 'discount',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'name' => 'Pajak',
                    'type' => 'add',
                    'value_mode' => 'both',
                    'is_visible' => true,
                    'sort_order' => 2,
                    'legacy_key' => 'tax',
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = collect([
            'transaction-fields-access',
            'transaction-fields-create',
            'transaction-fields-update',
            'transaction-fields-delete',
            'transaction-fields-reorder',
        ])->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        // Super-admin lama wajib dapat permission fitur baru.
        Role::where('name', 'super-admin')->first()?->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_adjustments');
        Schema::dropIfExists('transaction_fields');

        if (Schema::hasColumn('transactions', 'custom_reducing_total')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn(['custom_reducing_total', 'custom_additive_total']);
            });
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')
                ->whereIn('name', [
                    'transaction-fields-access',
                    'transaction-fields-create',
                    'transaction-fields-update',
                    'transaction-fields-delete',
                    'transaction-fields-reorder',
                ])
                ->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
