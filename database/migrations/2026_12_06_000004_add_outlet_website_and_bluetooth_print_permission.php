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
        // Website/sosmed outlet untuk header struk (header sepenuhnya dari outlet).
        if (Schema::hasTable('outlets') && ! Schema::hasColumn('outlets', 'website')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->string('website')->nullable()->after('email');
            });
        }

        // Toggle tampilan struk disimpan sebagai setting per outlet
        // (receipt_show_*), default tampil, jadi tidak perlu kolom baru.

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permission = Permission::firstOrCreate([
            'name' => 'transactions-print-bluetooth',
            'guard_name' => 'web',
        ]);

        Role::whereIn('name', ['super-admin', 'cashier'])
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (Schema::hasTable('outlets') && Schema::hasColumn('outlets', 'website')) {
            Schema::table('outlets', function (Blueprint $table) {
                $table->dropColumn('website');
            });
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('name', 'transactions-print-bluetooth')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
