<?php

namespace Tests\Feature\DineIn;

use App\Models\DineArea;
use App\Models\DineSession;
use App\Models\DiningTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DineTableManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->markEmailAsVerified();
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-access',
            'guard_name' => 'web',
        ]));
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-create',
            'guard_name' => 'web',
        ]));
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-delete',
            'guard_name' => 'web',
        ]));
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'dine-tables-update',
            'guard_name' => 'web',
        ]));
    }

    public function test_store_persists_initial_grid_position(): void
    {
        $this->actingAs($this->user)
            ->post(route('dine-tables.store'), [
                'name' => 'Meja Sudut',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 7,
                'pos_y' => 9,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('dine_tables', [
            'name' => 'Meja Sudut',
            'pos_x' => 7,
            'pos_y' => 9,
        ]);
    }

    public function test_store_rejects_positions_outside_floor_plan_grid(): void
    {
        $this->actingAs($this->user)
            ->post(route('dine-tables.store'), [
                'name' => 'Meja Invalid',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 25,
                'pos_y' => 15,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertSessionHasErrors(['pos_x', 'pos_y']);

        $this->assertDatabaseMissing('dine_tables', ['name' => 'Meja Invalid']);
    }

    public function test_index_filters_active_and_inactive_tables_independently(): void
    {
        $area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        $active = DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Aktif', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Nonaktif', 'is_active' => false]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['is_active' => 'active']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.id', $active->id)
                ->where('filters.is_active', 'active'));

        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['is_active' => 'inactive']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.name', 'Nonaktif')
                ->where('filters.is_active', 'inactive'));
    }

    public function test_index_includes_tables_without_area(): void
    {
        $area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Berarea', 'is_active' => true]);
        $tanpaArea = DiningTable::create(['dine_area_id' => null, 'name' => 'Tanpa Area', 'is_active' => true]);

        // Form meja menawarkan pilihan "Tanpa Area", jadi meja seperti ini
        // harus tetap tampil di halaman agar bisa diedit/dihapus/dipindah.
        $this->actingAs($this->user)
            ->get(route('dine-tables.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 2)
                ->where('tables', fn ($tables) => collect($tables)->contains('id', $tanpaArea->id)));
    }

    public function test_index_area_filter_none_returns_only_tables_without_area(): void
    {
        $area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Berarea', 'is_active' => true]);
        $tanpaArea = DiningTable::create(['dine_area_id' => null, 'name' => 'Tanpa Area', 'is_active' => true]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['area_id' => 'none']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.id', $tanpaArea->id));

        // Filter area tertentu tetap tidak memuat meja tanpa area.
        $this->actingAs($this->user)
            ->get(route('dine-tables.index', ['area_id' => $area->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->has('tables', 1)
                ->where('tables.0.name', 'Berarea'));
    }

    public function test_update_silent_from_floor_map_drag_skips_success_flash(): void
    {
        $table = DiningTable::create(['dine_area_id' => null, 'name' => 'Geser', 'is_active' => true]);

        // Seret denah punya toast sendiri ("Posisi meja diperbarui.");
        // flash sukses server akan jadi toast kedua di halaman meja.
        $this->actingAs($this->user)
            ->from(route('dine-tables.index'))
            ->patch(route('dine-tables.update', $table->id), [
                'name' => 'Geser',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 3,
                'pos_y' => 2,
                'sort_order' => 0,
                'is_active' => true,
                'silent' => true,
            ])
            ->assertRedirect(route('dine-tables.index'))
            ->assertSessionMissing('success');

        $this->assertDatabaseHas('dine_tables', ['id' => $table->id, 'pos_x' => 3, 'pos_y' => 2]);

        // Edit lewat form tetap flash sukses seperti biasa.
        $this->actingAs($this->user)
            ->from(route('dine-tables.index'))
            ->patch(route('dine-tables.update', $table->id), [
                'name' => 'Geser Baru',
                'capacity' => 4,
                'shape' => 'square',
                'pos_x' => 3,
                'pos_y' => 2,
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->assertRedirect(route('dine-tables.index'))
            ->assertSessionHas('success', 'Meja berhasil diperbarui.');
    }

    public function test_destroy_opened_table_is_rejected_and_error_flash_reaches_index(): void
    {
        $table = DiningTable::create(['dine_area_id' => null, 'name' => 'Sudah Dibuka', 'is_active' => true]);
        DineSession::create([
            'dine_table_id' => $table->id,
            'status' => DineSession::STATUS_OPEN,
            'opened_by' => $this->user->id,
            'opened_at' => now(),
        ]);

        // Meja yang sudah dibuka tidak bisa dihapus; penolakan harus
        // sampai ke halaman sebagai flash error, bukan toast sukses.
        $this->actingAs($this->user)
            ->from(route('dine-tables.index'))
            ->delete(route('dine-tables.destroy', $table->id))
            ->assertRedirect(route('dine-tables.index'))
            ->assertSessionHas('error', 'Meja memiliki riwayat sesi dan tidak dapat dihapus.')
            ->assertSessionMissing('success');

        $this->assertDatabaseHas('dine_tables', ['id' => $table->id]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->where('flash.error', 'Meja memiliki riwayat sesi dan tidak dapat dihapus.')
                ->where('flash.success', null));
    }

    public function test_destroy_empty_table_succeeds_with_success_flash_on_index(): void
    {
        $table = DiningTable::create(['dine_area_id' => null, 'name' => 'Kosong', 'is_active' => true]);

        $this->actingAs($this->user)
            ->from(route('dine-tables.index'))
            ->delete(route('dine-tables.destroy', $table->id))
            ->assertRedirect(route('dine-tables.index'))
            ->assertSessionHas('success', 'Meja berhasil dihapus.')
            ->assertSessionMissing('error');

        $this->assertDatabaseMissing('dine_tables', ['id' => $table->id]);

        $this->actingAs($this->user)
            ->get(route('dine-tables.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Tables/Index')
                ->where('flash.success', 'Meja berhasil dihapus.')
                ->where('flash.error', null));
    }

    public function test_destroy_area_with_tables_is_rejected_and_error_flash_reaches_index(): void
    {
        $area = DineArea::create(['name' => 'Area Terpakai', 'is_active' => true]);
        DiningTable::create(['dine_area_id' => $area->id, 'name' => 'Meja Area', 'is_active' => true]);

        $this->actingAs($this->user)
            ->from(route('dine-areas.index'))
            ->delete(route('dine-areas.destroy', $area->id))
            ->assertRedirect(route('dine-areas.index'))
            ->assertSessionHas('error', 'Area memiliki meja. Hapus atau pindahkan meja terlebih dahulu.')
            ->assertSessionMissing('success');

        $this->assertDatabaseHas('dine_areas', ['id' => $area->id]);

        $this->actingAs($this->user)
            ->get(route('dine-areas.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Areas/Index')
                ->where('flash.error', 'Area memiliki meja. Hapus atau pindahkan meja terlebih dahulu.')
                ->where('flash.success', null));
    }

    public function test_destroy_empty_area_succeeds_with_success_flash_on_index(): void
    {
        $area = DineArea::create(['name' => 'Area Kosong', 'is_active' => true]);

        $this->actingAs($this->user)
            ->from(route('dine-areas.index'))
            ->delete(route('dine-areas.destroy', $area->id))
            ->assertRedirect(route('dine-areas.index'))
            ->assertSessionHas('success', 'Area berhasil dihapus.')
            ->assertSessionMissing('error');

        $this->assertDatabaseMissing('dine_areas', ['id' => $area->id]);

        $this->actingAs($this->user)
            ->get(route('dine-areas.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DineIn/Areas/Index')
                ->where('flash.success', 'Area berhasil dihapus.')
                ->where('flash.error', null));
    }
}
