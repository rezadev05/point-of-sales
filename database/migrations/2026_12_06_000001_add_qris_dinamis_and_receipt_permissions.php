<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_settings', 'qris_enabled')) {
            Schema::table('payment_settings', function (Blueprint $table) {
                $table->boolean('qris_enabled')->default(false);
                $table->text('qris_string')->nullable();
            });
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = collect([
            'receipt-access',
            'receipt-update',
            'settings-qris-access',
            'settings-qris-update',
        ])->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        // Super-admin lama wajib dapat permission fitur baru.
        Role::where('name', 'super-admin')->first()?->givePermissionTo($permissions);

        // Jaga akses yang sudah ada: role dashboard-access dapat receipt,
        // role payment-settings dapat QRIS sesuai levelnya.
        $grantByExisting = function (string $existing, array $names) {
            $ids = Permission::whereIn('name', $names)->pluck('id');
            Role::whereHas('permissions', fn ($q) => $q->where('name', $existing))
                ->get()
                ->each(fn (Role $role) => $role->givePermissionTo($ids));
        };
        $grantByExisting('dashboard-access', ['receipt-access', 'receipt-update']);
        $grantByExisting('payment-settings-access', ['settings-qris-access']);
        $grantByExisting('payment-settings-update', ['settings-qris-update']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_settings', 'qris_enabled')) {
            Schema::table('payment_settings', function (Blueprint $table) {
                $table->dropColumn(['qris_enabled', 'qris_string']);
            });
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')
                ->whereIn('name', ['receipt-access', 'receipt-update', 'settings-qris-access', 'settings-qris-update'])
                ->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
