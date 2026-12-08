<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kirim struk 58mm ke WhatsApp pelanggan:
 * - tabel log aktivitas pengiriman (otomatis/manual, sukses/gagal,
 *   respons service apa adanya);
 * - setting toggle `wa_auto_receipt` (default mati);
 * - permission melihat log untuk manager + super-admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_receipt_logs')) {
            Schema::create('whatsapp_receipt_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('outlet_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
                // Nomor tujuan ternormalisasi format internasional (628xx);
                // null bila pelanggan tidak punya nomor.
                $table->string('target_phone')->nullable();
                // automatic | manual
                $table->string('type')->default('manual');
                // success | failed
                $table->string('status')->default('failed');
                // Isi pesan struk 58mm yang dikirim/dicoba kirim.
                $table->text('message')->nullable();
                // Respons atau alasan gagal dari whatsapp-service apa adanya.
                $table->text('response')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index(['type', 'created_at']);
            });
        }

        if (Schema::hasTable('settings')) {
            $exists = DB::table('settings')
                ->where('key', 'wa_auto_receipt')
                ->when(
                    Schema::hasColumn('settings', 'outlet_id'),
                    fn ($query) => $query->whereNull('outlet_id')
                )
                ->exists();

            if (! $exists) {
                $row = [
                    'key' => 'wa_auto_receipt',
                    'value' => '0',
                    'description' => 'Kirim struk 58mm otomatis ke WhatsApp setelah transaksi berhasil',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('settings', 'outlet_id')) {
                    $row['outlet_id'] = null;
                }
                DB::table('settings')->insert($row);
            }
        }

        $permission = Permission::firstOrCreate([
            'name' => 'whatsapp-receipt-logs-access',
            'guard_name' => 'web',
        ]);

        foreach (['super-admin', 'manager'] as $roleName) {
            Role::where('name', $roleName)->first()?->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_receipt_logs');

        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', 'wa_auto_receipt')->delete();
        }

        Permission::where('name', 'whatsapp-receipt-logs-access')
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
