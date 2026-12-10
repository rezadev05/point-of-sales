<?php

namespace Tests\Feature\Settings;

use App\Http\Resources\TransactionResource;
use App\Models\QuickCashNominal;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Timezone;
use App\Support\TransactionId;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\QuickCashNominalSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GeneralSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = [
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

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function sharedProps($response): array
    {
        return json_decode(json_encode($response->viewData('page')), true)['props'];
    }

    public function test_migration_seeds_default_quick_cash_nominals(): void
    {
        $this->assertSame(
            [10000, 20000, 50000, 100000],
            QuickCashNominal::activeAmounts()
        );
    }

    public function test_quick_cash_seeder_only_fills_empty_table(): void
    {
        QuickCashNominal::query()->delete();
        $this->seed(QuickCashNominalSeeder::class);
        $this->assertSame([10000, 20000, 50000, 100000], QuickCashNominal::activeAmounts());

        QuickCashNominal::where('amount', 10000)->update(['amount' => 5000]);
        $this->seed(QuickCashNominalSeeder::class);
        $this->assertSame([5000, 20000, 50000, 100000], QuickCashNominal::activeAmounts());
        $this->assertSame(4, QuickCashNominal::count());
    }

    public function test_seeders_grant_super_admin_all_and_manager_access_only(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $superAdmin = Role::where('name', 'super-admin')->firstOrFail();
        $manager = Role::where('name', 'manager')->firstOrFail();

        foreach (self::PERMISSIONS as $permission) {
            $this->assertTrue($superAdmin->hasPermissionTo($permission), "super-admin missing {$permission}");
            if (str_ends_with($permission, '-access')) {
                $this->assertTrue($manager->hasPermissionTo($permission), "manager missing {$permission}");
            } else {
                $this->assertFalse($manager->hasPermissionTo($permission), "manager should not have {$permission}");
            }
        }
    }

    public function test_general_page_requires_any_access_permission(): void
    {
        $this->actingAs($this->userWith(['dashboard-access']))
            ->get(route('settings.general'))
            ->assertForbidden();

        $this->actingAs($this->userWith(['settings-timezone-access']))
            ->get(route('settings.general'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Settings/General')
                ->where('can.timezoneAccess', true)
                ->where('can.timezoneUpdate', false)
                ->where('can.brandingAccess', false)
                ->where('settings.timezone', 'Asia/Jakarta')
            );
    }

    public function test_branding_upload_replace_and_remove(): void
    {
        Storage::fake('public');
        $user = $this->userWith(['settings-branding-access', 'settings-branding-update']);

        $this->actingAs($user)
            ->post(route('settings.general.branding.update'), [
                'web_logo' => UploadedFile::fake()->image('logo.png', 200, 80),
                'favicon' => UploadedFile::fake()->create('favicon.ico', 10, 'image/x-icon'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $logo = Setting::get('web_logo');
        $favicon = Setting::get('favicon');
        $this->assertNotEmpty($logo);
        $this->assertNotEmpty($favicon);
        Storage::disk('public')->assertExists($logo);
        Storage::disk('public')->assertExists($favicon);

        // Ganti logo: file lama terhapus.
        $this->actingAs($user)
            ->post(route('settings.general.branding.update'), [
                'web_logo' => UploadedFile::fake()->image('logo-baru.jpg', 200, 80),
            ])
            ->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing($logo);
        Storage::disk('public')->assertExists(Setting::get('web_logo'));

        // Hapus keduanya kembali ke bawaan.
        $this->actingAs($user)
            ->post(route('settings.general.branding.update'), [
                'remove_web_logo' => true,
                'remove_favicon' => true,
            ])
            ->assertSessionHasNoErrors();
        $this->assertNull(Setting::get('web_logo'));
        $this->assertNull(Setting::get('favicon'));
    }

    public function test_branding_validation_and_permission(): void
    {
        Storage::fake('public');
        $viewer = $this->userWith(['settings-branding-access']);
        $this->actingAs($viewer)
            ->post(route('settings.general.branding.update'), [
                'web_logo' => UploadedFile::fake()->image('logo.png'),
            ])
            ->assertForbidden();

        $editor = $this->userWith(['settings-branding-update']);
        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), [
                'web_logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
            ])
            ->assertSessionHasErrors('web_logo');

        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), [
                'favicon' => UploadedFile::fake()->create('favicon.txt', 10, 'text/plain'),
            ])
            ->assertSessionHasErrors('favicon');

        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), [
                'web_logo' => UploadedFile::fake()->image('besar.png')->size(3000),
            ])
            ->assertSessionHasErrors('web_logo');
    }

    public function test_website_title_saved_used_in_shared_props_and_blade_with_fallback(): void
    {
        Storage::fake('public');

        // Belum diatur: fallback Dikasir di shared props + title blade.
        $response = $this->get('/login')->assertOk();
        $this->assertSame('Dikasir', $this->sharedProps($response)['appSettings']['websiteTitle']);
        $response->assertSee('<title data-inertia>Dikasir</title>', false);

        // Tanpa permission update branding ditolak, setting tidak berubah.
        $viewer = $this->userWith(['settings-branding-access']);
        $this->actingAs($viewer)
            ->post(route('settings.general.branding.update'), ['website_title' => 'Kasir Saya'])
            ->assertForbidden();
        $this->assertNull(Setting::get('website_title'));

        // Tersimpan (di-trim) oleh pemegang settings-branding-update.
        $editor = $this->userWith(['settings-branding-access', 'settings-branding-update']);
        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), ['website_title' => '  Kasir D Celup  '])
            ->assertSessionHasNoErrors();
        $this->assertSame('Kasir D Celup', Setting::get('website_title'));

        // Terpakai di shared props, blade, dan props halaman Pengaturan Umum.
        // (/login me-redirect user yang sudah login, jadi logout dulu.)
        auth()->logout();
        $response = $this->get('/login')->assertOk();
        $this->assertSame('Kasir D Celup', $this->sharedProps($response)['appSettings']['websiteTitle']);
        $response->assertSee('<title data-inertia>Kasir D Celup</title>', false);
        $this->actingAs($editor)
            ->get(route('settings.general'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('settings.website_title', 'Kasir D Celup'));

        // Terlalu panjang ditolak, nilai lama bertahan.
        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), ['website_title' => str_repeat('a', 61)])
            ->assertSessionHasErrors('website_title');
        $this->assertSame('Kasir D Celup', Setting::get('website_title'));

        // Submit branding tanpa field website_title tidak mengosongkannya.
        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), ['remove_web_logo' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame('Kasir D Celup', Setting::get('website_title'));

        // Dikosongkan kembali ke fallback Dikasir.
        $this->actingAs($editor)
            ->post(route('settings.general.branding.update'), ['website_title' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull(Setting::get('website_title'));
        auth()->logout();
        $response = $this->get('/login')->assertOk();
        $this->assertSame('Dikasir', $this->sharedProps($response)['appSettings']['websiteTitle']);
        $response->assertSee('<title data-inertia>Dikasir</title>', false);
    }

    public function test_quick_cash_nominal_crud_reorder_and_gating(): void
    {
        $user = $this->userWith([
            'settings-quick-nominals-access',
            'settings-quick-nominals-create',
            'settings-quick-nominals-update',
            'settings-quick-nominals-delete',
            'settings-quick-nominals-reorder',
        ]);

        $this->actingAs($user)
            ->post(route('settings.quick-cash-nominals.store'), ['amount' => 75000])
            ->assertSessionHasNoErrors();
        $nominal = QuickCashNominal::where('amount', 75000)->firstOrFail();
        $this->assertTrue($nominal->is_active);
        $this->assertSame(5, $nominal->sort_order);

        // Duplikat ditolak.
        $this->actingAs($user)
            ->post(route('settings.quick-cash-nominals.store'), ['amount' => 75000])
            ->assertSessionHasErrors('amount');

        $this->actingAs($user)
            ->put(route('settings.quick-cash-nominals.update', $nominal), [
                'amount' => 80000,
                'is_active' => false,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame([10000, 20000, 50000, 100000], QuickCashNominal::activeAmounts());

        // Reorder: nominal terakhir naik satu posisi.
        $this->actingAs($user)
            ->post(route('settings.quick-cash-nominals.reorder', $nominal), ['direction' => 'up'])
            ->assertSessionHasNoErrors();
        $this->assertSame(
            [10000, 20000, 50000, 80000, 100000],
            QuickCashNominal::ordered()->pluck('amount')->all()
        );

        $this->actingAs($user)
            ->delete(route('settings.quick-cash-nominals.destroy', $nominal))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('quick_cash_nominals', ['id' => $nominal->id]);

        // Access saja tidak bisa mengubah.
        $viewer = $this->userWith(['settings-quick-nominals-access']);
        $this->actingAs($viewer)
            ->post(route('settings.quick-cash-nominals.store'), ['amount' => 12345])
            ->assertForbidden();
    }

    public function test_transaction_id_prefix_default_custom_and_reset(): void
    {
        $this->assertSame('TRX', TransactionId::prefix());
        $this->assertMatchesRegularExpression('/^TRX-[A-Z0-9]{10}$/', TransactionId::generate());

        $user = $this->userWith(['settings-transaction-id-update']);
        $this->actingAs($user)
            ->post(route('settings.general.transaction-id.update'), [
                'transaction_id_prefix' => 'DC-01',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('DC-01', TransactionId::prefix());
        $first = TransactionId::generate();
        $second = TransactionId::generate();
        $this->assertMatchesRegularExpression('/^DC-01-[A-Z0-9]{10}$/', $first);
        $this->assertNotSame($first, $second);

        // Prefix tidak aman ditolak.
        foreach (['DC 01', 'DC/01', '-DC', 'PREFIXTERLALUPANJANG'] as $invalid) {
            $this->actingAs($user)
                ->post(route('settings.general.transaction-id.update'), [
                    'transaction_id_prefix' => $invalid,
                ])
                ->assertSessionHasErrors('transaction_id_prefix');
        }

        // Kosong kembali ke format lama.
        $this->actingAs($user)
            ->post(route('settings.general.transaction-id.update'), [
                'transaction_id_prefix' => '',
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('TRX', TransactionId::prefix());
    }

    public function test_timezone_default_update_validation_and_conversion(): void
    {
        $this->assertSame('Asia/Jakarta', Timezone::current());

        $instant = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        $this->assertSame('07:00', Timezone::format($instant, 'H:i'));

        $user = $this->userWith(['settings-timezone-update']);
        $this->actingAs($user)
            ->post(route('settings.general.timezone.update'), ['timezone' => 'Asia/Makassar'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Asia/Makassar', Timezone::current());
        $this->assertSame('08:00', Timezone::format($instant, 'H:i'));
        // Instant asli tidak berubah.
        $this->assertSame('00:00', $instant->format('H:i'));

        $this->actingAs($user)
            ->post(route('settings.general.timezone.update'), ['timezone' => 'Asia/Jayapura'])
            ->assertSessionHasNoErrors();
        $this->assertSame('09:00', Timezone::format($instant, 'H:i'));

        $this->actingAs($user)
            ->post(route('settings.general.timezone.update'), ['timezone' => 'Bukan/Zona'])
            ->assertSessionHasErrors('timezone');
    }

    public function test_shared_props_contract_metadata_only_from_general_settings(): void
    {
        // Data toko terisi, Pengaturan Umum kosong: metadata web harus
        // bawaan aplikasi, bukan nama/logo toko.
        Setting::set('store_name', 'Nama Toko Berbeda');
        Setting::set('store_logo', 'store/logo-toko.png');
        QuickCashNominal::where('amount', 20000)->update(['is_active' => false]);

        $response = $this->get('/login');
        $response->assertOk();
        $props = $this->sharedProps($response);

        $this->assertSame('Dikasir', $props['appSettings']['websiteTitle']);
        $this->assertNull($props['appSettings']['webLogo']);
        $this->assertNull($props['appSettings']['favicon']);
        $this->assertSame('Asia/Jakarta', $props['appSettings']['timezone']);
        $this->assertSame('TRX', $props['appSettings']['transactionIdPrefix']);
        $this->assertSame([10000, 50000, 100000], $props['quickCashNominals']);

        Setting::set('website_title', 'Judul Umum');
        Setting::set('web_logo', 'branding/logo-web.png');
        Setting::set('favicon', 'branding/favicon.png');
        Setting::set('timezone', 'Asia/Jayapura');
        Setting::set('transaction_id_prefix', 'DC');

        $props = $this->sharedProps($this->get('/login')->assertOk());
        $this->assertSame('Judul Umum', $props['appSettings']['websiteTitle']);
        $this->assertStringEndsWith('/storage/branding/logo-web.png', $props['appSettings']['webLogo']);
        $this->assertStringEndsWith('/storage/branding/favicon.png', $props['appSettings']['favicon']);
        $this->assertSame('Asia/Jayapura', $props['appSettings']['timezone']);
        $this->assertSame('DC', $props['appSettings']['transactionIdPrefix']);
    }

    public function test_favicon_custom_rendered_in_blade_with_fallback(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('/favicon.ico', false);

        Setting::set('favicon', 'branding/favicon-custom.png');

        $this->get('/login')
            ->assertOk()
            ->assertSee('/storage/branding/favicon-custom.png', false)
            ->assertDontSee('/favicon.svg', false);
    }

    public function test_transaction_resource_local_time_and_api_general(): void
    {
        Setting::set('timezone', 'Asia/Makassar');
        Setting::set('store_name', 'Nama Toko Berbeda');
        Setting::set('store_logo', 'store/logo-toko.png');

        $transaction = new Transaction([
            'invoice' => 'TRX-TEST',
            'grand_total' => 10000,
        ]);
        $transaction->created_at = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');

        $payload = (new TransactionResource($transaction))->toArray(Request::create('/'));
        $this->assertSame('Asia/Makassar', $payload['timezone']);
        $this->assertSame('2026-01-01 08:00:00', $payload['created_at_local']);
        $this->assertStringContainsString('2026-01-01T00:00:00', $payload['created_at']);

        $user = $this->userWith(['dashboard-access']);
        Sanctum::actingAs($user, ['dashboard-access']);
        $this->getJson('/api/v1/settings/general')
            ->assertOk()
            ->assertJsonPath('data.appSettings.websiteTitle', 'Dikasir')
            ->assertJsonPath('data.appSettings.webLogo', null)
            ->assertJsonPath('data.appSettings.timezone', 'Asia/Makassar')
            ->assertJsonPath('data.appSettings.transactionIdPrefix', 'TRX')
            ->assertJsonPath('data.quickCashNominals', [10000, 20000, 50000, 100000]);
    }
}
