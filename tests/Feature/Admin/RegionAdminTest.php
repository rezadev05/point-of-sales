<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RegionAdminTest extends TestCase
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

        $now = now();

        DB::table('indonesia_provinces')->insert([
            ['code' => '32', 'name' => 'JAWA BARAT', 'created_at' => $now, 'updated_at' => $now],
            ['code' => '33', 'name' => 'JAWA TENGAH', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_cities')->insert([
            ['code' => '3207', 'province_code' => '32', 'name' => 'KABUPATEN CIAMIS', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_districts')->insert([
            ['code' => '320713', 'city_code' => '3207', 'name' => 'PAMARICAN', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('indonesia_villages')->insert([
            ['code' => '3207132001', 'district_code' => '320713', 'name' => 'KERTAHAYU', 'created_at' => $now, 'updated_at' => $now],
            ['code' => '3207132002', 'district_code' => '320713', 'name' => 'BANJARSARI', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function customerWithRegion(): Customer
    {
        return Customer::create([
            'name' => 'Pelanggan Wilayah',
            'no_telp' => '081200000202',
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

    public function test_index_lists_provinces_and_cascades_to_children(): void
    {
        $this->get(route('regions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Settings/Regions')
                ->where('level', 'province')
                ->where('items.total', 2)
                ->where('items.data.0.name', 'JAWA BARAT')
                ->where('items.data.0.children_count', 1));

        $this->get(route('regions.index', ['level' => 'regency', 'parent' => '32']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('level', 'regency')
                ->where('parent.name', 'JAWA BARAT')
                ->where('breadcrumb.0.code', '32')
                ->where('items.data.0.name', 'KABUPATEN CIAMIS'));

        $this->get(route('regions.index', ['level' => 'village', 'parent' => '320713', 'search' => 'kerta']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.total', 1)
                ->where('items.data.0.name', 'KERTAHAYU')
                ->where('breadcrumb.2.name', 'PAMARICAN'));
    }

    public function test_store_creates_each_level_with_automatic_code(): void
    {
        $this->post(route('regions.store'), ['level' => 'province', 'name' => 'Provinsi Baru'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('indonesia_provinces', ['code' => '34', 'name' => 'PROVINSI BARU']);

        $this->post(route('regions.store'), ['level' => 'regency', 'parent_code' => '32', 'name' => 'Kabupaten Baru'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('indonesia_cities', ['code' => '3208', 'province_code' => '32', 'name' => 'KABUPATEN BARU']);

        $this->post(route('regions.store'), ['level' => 'district', 'parent_code' => '3207', 'name' => 'Kecamatan Baru'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('indonesia_districts', ['code' => '320714', 'city_code' => '3207', 'name' => 'KECAMATAN BARU']);

        $this->post(route('regions.store'), ['level' => 'village', 'parent_code' => '320713', 'name' => 'Desa Baru'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('indonesia_villages', ['code' => '3207132003', 'district_code' => '320713', 'name' => 'DESA BARU']);
    }

    public function test_store_rejects_missing_parent_and_empty_name(): void
    {
        $this->post(route('regions.store'), ['level' => 'regency', 'parent_code' => '99', 'name' => 'Kabupaten X'])
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('indonesia_cities', ['name' => 'KABUPATEN X']);

        $this->post(route('regions.store'), ['level' => 'province', 'name' => ''])
            ->assertSessionHasErrors('name');
    }

    public function test_update_renames_region_and_customer_snapshot(): void
    {
        $customer = $this->customerWithRegion();

        $this->put(route('regions.update', ['level' => 'regency', 'code' => '3207']), ['name' => 'Kabupaten Ciamis Baru'])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('indonesia_cities', ['code' => '3207', 'name' => 'KABUPATEN CIAMIS BARU']);
        $this->assertSame('KABUPATEN CIAMIS BARU', $customer->fresh()->regency_name);
        $this->assertSame('3207', $customer->fresh()->regency_id);

        // Dropdown pelanggan memakai tabel yang sama: nama baru langsung tampil.
        $this->get(route('regions.regencies', ['province_id' => '32']))
            ->assertOk()
            ->assertJsonFragment(['code' => '3207', 'name' => 'KABUPATEN CIAMIS BARU']);
    }

    public function test_destroy_rejects_region_with_children_or_customers(): void
    {
        $this->customerWithRegion();

        $this->delete(route('regions.destroy', ['level' => 'province', 'code' => '32']))
            ->assertSessionHas('error', 'Provinsi tidak dapat dihapus karena masih memiliki Kabupaten/Kota di bawahnya. Hapus Kabupaten/Kota terlebih dahulu.');
        $this->assertDatabaseHas('indonesia_provinces', ['code' => '32']);

        $this->delete(route('regions.destroy', ['level' => 'village', 'code' => '3207132001']))
            ->assertSessionHas('error', 'Kelurahan/Desa tidak dapat dihapus karena masih dipakai data pelanggan.');
        $this->assertDatabaseHas('indonesia_villages', ['code' => '3207132001']);
    }

    public function test_destroy_removes_free_region(): void
    {
        $this->delete(route('regions.destroy', ['level' => 'village', 'code' => '3207132002']))
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('indonesia_villages', ['code' => '3207132002']);

        $this->delete(route('regions.destroy', ['level' => 'province', 'code' => '33']))
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('indonesia_provinces', ['code' => '33']);
    }

    public function test_manager_can_access_and_cashier_is_forbidden(): void
    {
        $manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $manager->markEmailAsVerified();
        $this->actingAs($manager)
            ->get(route('regions.index'))
            ->assertOk();

        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $cashier->markEmailAsVerified();
        $this->actingAs($cashier);

        $this->get(route('regions.index'))->assertForbidden();
        $this->post(route('regions.store'), ['level' => 'province', 'name' => 'X'])->assertForbidden();
        $this->put(route('regions.update', ['level' => 'province', 'code' => '32']), ['name' => 'X'])->assertForbidden();
        $this->delete(route('regions.destroy', ['level' => 'province', 'code' => '33']))->assertForbidden();

        $this->assertDatabaseHas('indonesia_provinces', ['code' => '33', 'name' => 'JAWA TENGAH']);
    }
}
