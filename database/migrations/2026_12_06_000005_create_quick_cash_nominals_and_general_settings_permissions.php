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
    /** @var list<string> */
    private array $permissions = [
        'settings-branding-access',
        'settings-branding-update',
        'settings-quick-nominals-access',
        'settings-quick-nominals-create',
        'settings-quick-nominals-update',
        'settings-quick-nominals-delete',
        'settings-quick-nominals-reorder',
        'settings-transaction-id-access',
        'settings-transaction-id-update',
        'settings-timezone-access',
        'settings-timezone-update',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('quick_cash_nominals')) {
            Schema::create('quick_cash_nominals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('amount');
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // Nominal bawaan hanya bila tabel kosong agar demo lokal
        // langsung punya tombol nominal cepat dan pilihan admin
        // yang sudah diubah tidak ditimpa.
        if (DB::table('quick_cash_nominals')->count() === 0) {
            $now = now();
            DB::table('quick_cash_nominals')->insert(
                collect([10000, 20000, 50000, 100000])
                    ->map(fn (int $amount, int $index) => [
                        'amount' => $amount,
                        'sort_order' => $index + 1,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all()
            );
        }

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = collect($this->permissions)
            ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        // Super-admin lama wajib dapat semua permission fitur baru.
        Role::where('name', 'super-admin')->first()?->givePermissionTo($permissions);

        // Manager hanya boleh melihat (access), sama seperti RoleSeeder.
        $accessOnly = $permissions->filter(fn (Permission $permission) => str_ends_with($permission->name, '-access'));
        Role::where('name', 'manager')->first()?->givePermissionTo($accessOnly);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_cash_nominals');

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->whereIn('name', $this->permissions)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
