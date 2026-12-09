<?php

use Database\Seeders\RegionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Isi data wilayah Indonesia bila tabelnya masih kosong.
     *
     * Instalasi lama tidak pernah menjalankan seeder wilayah, sehingga
     * dropdown provinsi/kabupaten/kecamatan/kelurahan di form pelanggan
     * kosong dan tidak bisa dipilih. Migrasi ini memperbaikinya otomatis
     * saat `php artisan migrate` dijalankan; RegionSeeder idempoten dan
     * melewati level yang sudah terisi.
     *
     * Di lingkungan testing dilewati agar RefreshDatabase tidak mengisi
     * puluhan ribu baris kelurahan di setiap tes; tes yang butuh wilayah
     * mengisi fixture kecilnya sendiri atau menjalankan RegionSeeder.
     */
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $prefix = config('laravolt.indonesia.table_prefix', 'indonesia_');

        foreach (['provinces', 'cities', 'districts', 'villages'] as $table) {
            if (Schema::hasTable($prefix.$table) && ! DB::table($prefix.$table)->exists()) {
                (new RegionSeeder)->run();

                return;
            }
        }
    }

    public function down(): void
    {
        // Data wilayah adalah data referensi; tidak dihapus saat rollback
        // agar pilihan wilayah pelanggan yang sudah tersimpan tidak rusak.
    }
};
