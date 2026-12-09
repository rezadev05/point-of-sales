<?php

namespace Tests\Feature\Customers;

use App\Models\Customer;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RegionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerRegionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);

        $this->seedRegionFixtures();
    }

    private function seedRegionFixtures(): void
    {
        $now = now();

        DB::table('indonesia_provinces')->insert([
            ['code' => '32', 'name' => 'JAWA BARAT', 'created_at' => $now, 'updated_at' => $now],
            ['code' => '33', 'name' => 'JAWA TENGAH', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_cities')->insert([
            ['code' => '3207', 'province_code' => '32', 'name' => 'KABUPATEN CIAMIS', 'created_at' => $now, 'updated_at' => $now],
            ['code' => '3301', 'province_code' => '33', 'name' => 'KABUPATEN CILACAP', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_districts')->insert([
            ['code' => '320713', 'city_code' => '3207', 'name' => 'PAMARICAN', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_villages')->insert([
            ['code' => '3207132001', 'district_code' => '320713', 'name' => 'KERTAHAYU', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function customerWithRegion(): Customer
    {
        return Customer::create([
            'name' => 'Pelanggan Wilayah',
            'no_telp' => '081200000101',
            'address' => 'Jl. Raya Banjarsari',
            'province_id' => '32',
            'province_name' => 'JAWA BARAT',
            'regency_id' => '3207',
            'regency_name' => 'KABUPATEN CIAMIS',
            'district_id' => '320713',
            'district_name' => 'PAMARICAN',
            'village_id' => '3207132001',
            'village_name' => 'KERTAHAYU',
        ]);
    }

    public function test_edit_page_provides_saved_region_options(): void
    {
        $customer = $this->customerWithRegion();

        $this->get(route('customers.edit', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Customers/Edit')
                ->where('customer.province_id', '32')
                ->where('customer.regency_id', '3207')
                ->where('customer.district_id', '320713')
                ->where('customer.village_id', '3207132001')
                ->has('provinces', 2)
                ->where('provinces.0.code', '32')
                ->has('regencies', 1)
                ->where('regencies.0.code', '3207')
                ->has('districts', 1)
                ->where('districts.0.code', '320713')
                ->has('villages', 1)
                ->where('villages.0.code', '3207132001'));
    }

    public function test_create_page_provides_provinces_and_cascade_endpoints(): void
    {
        $this->get(route('customers.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Customers/Create')
                ->has('provinces', 2));

        $this->getJson(route('regions.regencies', ['province_id' => '32']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', '3207');

        $this->getJson(route('regions.districts', ['regency_id' => '3207']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', '320713');

        $this->getJson(route('regions.villages', ['district_id' => '320713']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.code', '3207132001');
    }

    public function test_update_and_store_save_region_selection(): void
    {
        $customer = $this->customerWithRegion();

        $this->put(route('customers.update', $customer), [
            'name' => 'Pelanggan Wilayah',
            'no_telp' => '081200000101',
            'address' => 'Jl. Raya Banjarsari',
            'province_id' => '33',
            'regency_id' => '3301',
            'district_id' => '320713',
            'village_id' => '3207132001',
        ])->assertRedirect(route('customers.index'));

        $customer->refresh();
        $this->assertSame('33', $customer->province_id);
        $this->assertSame('JAWA TENGAH', $customer->province_name);
        $this->assertSame('3301', $customer->regency_id);
        $this->assertSame('KABUPATEN CILACAP', $customer->regency_name);

        $this->post(route('customers.store'), [
            'name' => 'Pelanggan Baru',
            'no_telp' => '081200000102',
            'address' => 'Jl. Baru',
            'province_id' => '32',
            'regency_id' => '3207',
            'district_id' => '320713',
            'village_id' => '3207132001',
        ])->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'name' => 'Pelanggan Baru',
            'province_id' => '32',
            'province_name' => 'JAWA BARAT',
            'village_id' => '3207132001',
            'village_name' => 'KERTAHAYU',
        ]);
    }

    public function test_region_seeder_fills_empty_tables_and_is_idempotent(): void
    {
        DB::table('indonesia_villages')->delete();
        DB::table('indonesia_districts')->delete();
        DB::table('indonesia_cities')->delete();
        DB::table('indonesia_provinces')->delete();

        $this->assertSame(0, DB::table('indonesia_provinces')->count());

        (new RegionSeeder)->run();

        $provinces = DB::table('indonesia_provinces')->count();
        $cities = DB::table('indonesia_cities')->count();
        $districts = DB::table('indonesia_districts')->count();
        $villages = DB::table('indonesia_villages')->count();

        $this->assertGreaterThanOrEqual(34, $provinces);
        $this->assertGreaterThan(500, $cities);
        $this->assertGreaterThan(7000, $districts);
        $this->assertGreaterThan(80000, $villages);
        $this->assertDatabaseHas('indonesia_provinces', ['code' => '32', 'name' => 'JAWA BARAT']);

        // Menjalankan ulang tidak menggandakan data.
        (new RegionSeeder)->run();

        $this->assertSame($provinces, DB::table('indonesia_provinces')->count());
        $this->assertSame($villages, DB::table('indonesia_villages')->count());
    }
}
