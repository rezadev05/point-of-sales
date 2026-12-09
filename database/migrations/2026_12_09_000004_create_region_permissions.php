<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permission halaman admin data wilayah (provinsi s.d. kelurahan)
 * untuk manager + super-admin. Kasir tidak mendapatkannya.
 */
return new class extends Migration
{
    /** @var array<int, string> */
    private array $permissions = [
        'regions-access',
        'regions-create',
        'regions-update',
        'regions-delete',
    ];

    public function up(): void
    {
        $permissions = collect($this->permissions)->map(
            fn (string $name) => Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ])
        );

        foreach (['super-admin', 'manager'] as $roleName) {
            Role::where('name', $roleName)->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissions)
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
