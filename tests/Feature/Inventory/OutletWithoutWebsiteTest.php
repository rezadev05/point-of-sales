<?php

namespace Tests\Feature\Inventory;

use App\Models\Outlet;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OutletWithoutWebsiteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole(Role::findByName('super-admin'));
        $user->markEmailAsVerified();

        return $user;
    }

    public function test_outlets_table_has_no_website_column(): void
    {
        $this->assertFalse(Schema::hasColumn('outlets', 'website'));
    }

    public function test_web_store_and_update_ignore_outlet_website(): void
    {
        $user = $this->admin();

        $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->post(route('settings.outlets.store'), [
                'name' => 'Malabar',
                'code' => 'MAL',
                'warehouse_name' => 'Gudang Malabar',
                'warehouse_code' => 'WH-MAL',
                'is_sales_enabled' => true,
                'phone' => '081111111111',
                'website' => '@malabar',
                'current_password' => 'password',
            ])
            ->assertRedirect(route('settings.outlets.index'));

        $outlet = Outlet::where('code', 'MAL')->firstOrFail();
        $this->assertArrayNotHasKey('website', $outlet->getAttributes());

        $this->withSession($this->recentlyConfirmedSession())->actingAs($user)
            ->put(route('settings.outlets.update', $outlet), [
                'name' => 'Malabar',
                'code' => 'MAL',
                'is_active' => true,
                'is_sales_enabled' => true,
                'phone' => '081111111111',
                'website' => 'https://malabar.example.id',
                'current_password' => 'password',
            ])
            ->assertSessionHas('success');

        $this->assertArrayNotHasKey('website', $outlet->fresh()->getAttributes());
    }

    public function test_api_update_ignores_outlet_website(): void
    {
        $user = $this->admin();
        $outlet = Outlet::create(['code' => 'MAL', 'name' => 'Malabar']);
        Sanctum::actingAs($user, ['*']);
        cache()->put('api_step_up:user:'.$user->id, time());

        $this->putJson(route('api.settings.outlets.update', $outlet), [
            'name' => 'Malabar',
            'code' => 'MAL',
            'is_active' => true,
            'is_sales_enabled' => true,
            'website' => '@malabar.api',
            'current_password' => 'password',
        ])->assertOk()->assertJsonMissingPath('data.website');

        $this->assertArrayNotHasKey('website', $outlet->fresh()->getAttributes());
    }
}
