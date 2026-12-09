<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravolt\Indonesia\Seeds\CitiesSeeder;
use Laravolt\Indonesia\Seeds\DistrictsSeeder;
use Laravolt\Indonesia\Seeds\ProvincesSeeder;
use Laravolt\Indonesia\Seeds\VillagesSeeder;

/**
 * Mengisi data wilayah Indonesia (provinsi, kota/kabupaten, kecamatan,
 * kelurahan) dari CSV bawaan paket laravolt/indonesia.
 *
 * Tanpa data ini dropdown wilayah di form pelanggan/member kosong dan
 * tidak bisa dipilih. Seeder ini idempoten: level yang tabelnya sudah
 * terisi dilewati, jadi aman dijalankan berulang dan tidak menimpa
 * data yang sudah ada.
 */
class RegionSeeder extends Seeder
{
    public function run(): void
    {
        $prefix = config('laravolt.indonesia.table_prefix', 'indonesia_');

        $levels = [
            'provinces' => ProvincesSeeder::class,
            'cities' => CitiesSeeder::class,
            'districts' => DistrictsSeeder::class,
            'villages' => VillagesSeeder::class,
        ];

        foreach ($levels as $table => $seeder) {
            $table = $prefix.$table;

            if (! Schema::hasTable($table)) {
                continue;
            }

            if (DB::table($table)->exists()) {
                continue;
            }

            (new $seeder)->run();
        }
    }
}
