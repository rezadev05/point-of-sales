<?php

namespace Tests\Feature\Settings;

use App\Models\CashierShift;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AppIdentityTest extends TestCase
{
    use RefreshDatabase;

    private function storePng(string $path, int $size = 64): void
    {
        $image = imagecreatetruecolor($size, $size);
        $red = imagecolorallocate($image, 200, 30, 30);
        imagefilledrectangle($image, 0, 0, $size, $size, $red);
        ob_start();
        imagepng($image);
        Storage::disk('public')->put($path, ob_get_clean());
        imagedestroy($image);
    }

    public function test_manifest_falls_back_to_default_identity_without_admin_settings(): void
    {
        $response = $this->get('/manifest.webmanifest')->assertOk();

        $manifest = json_decode($response->getContent(), true);
        $this->assertSame('Dikasir — Sistem Kasir untuk UMKM', $manifest['name']);
        $this->assertSame('Dikasir', $manifest['short_name']);
        $this->assertSame('/images/icon-192.png', $manifest['icons'][0]['src']);
        $this->assertSame('/images/maskable-512.png', $manifest['icons'][2]['src']);
    }

    public function test_manifest_and_icons_follow_admin_title_logo_and_favicon(): void
    {
        Storage::fake('public');
        $this->storePng('branding/favicon.png');
        $this->storePng('branding/logo.png');

        Setting::set('website_title', "D'Celup Chicken Crispy");
        Setting::set('favicon', 'branding/favicon.png');
        Setting::set('web_logo', 'branding/logo.png');

        $manifest = json_decode($this->get('/manifest.webmanifest')->assertOk()->getContent(), true);
        $this->assertSame("D'Celup Chicken Crispy", $manifest['name']);
        $this->assertStringStartsWith("D'Celup", $manifest['short_name']);
        $this->assertStringContainsString('/pwa-icon/192.png?v=', $manifest['icons'][0]['src']);
        $this->assertStringContainsString('/pwa-icon/512.png?v=', $manifest['icons'][1]['src']);
        $this->assertStringContainsString('maskable=1', $manifest['icons'][2]['src']);

        // Ikon dirender dari favicon admin pada ukuran PWA yang diminta.
        $icon = $this->get('/pwa-icon/192.png')->assertOk();
        $this->assertSame('image/png', $icon->headers->get('Content-Type'));
        $size = getimagesizefromstring($icon->getContent());
        $this->assertSame([192, 192], [$size[0], $size[1]]);

        $apple = $this->get('/pwa-icon/180.png')->assertOk();
        $appleSize = getimagesizefromstring($apple->getContent());
        $this->assertSame([180, 180], [$appleSize[0], $appleSize[1]]);

        // Ukuran di luar daftar ditolak bersih.
        $this->get('/pwa-icon/999.png')->assertNotFound();
    }

    public function test_page_head_uses_admin_identity_and_version_changes_with_settings(): void
    {
        Storage::fake('public');
        $this->storePng('branding/favicon.png');
        Setting::set('app_setup_completed', '1');
        Setting::set('website_title', 'Toko Contoh');
        Setting::set('favicon', 'branding/favicon.png');

        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('<title data-inertia>Toko Contoh</title>', $html);
        $this->assertStringContainsString('rel="manifest" href="http://localhost/manifest.webmanifest?v=', $html);
        $this->assertStringContainsString('name="application-name" content="Toko Contoh"', $html);
        $this->assertStringContainsString('property="og:site_name" content="Toko Contoh"', $html);
        $this->assertStringContainsString('rel="apple-touch-icon" href="http://localhost/pwa-icon/180.png?v=', $html);
        $this->assertStringNotContainsString('href="/manifest.json"', $html);

        preg_match('/manifest\.webmanifest\?v=([a-z0-9]+)/', $html, $first);

        Setting::set('website_title', 'Toko Berubah');
        $htmlAfter = $this->get('/login')->assertOk()->getContent();
        preg_match('/manifest\.webmanifest\?v=([a-z0-9]+)/', $htmlAfter, $second);

        $this->assertNotSame($first[1], $second[1]);
        $this->assertStringContainsString('<title data-inertia>Toko Berubah</title>', $htmlAfter);
    }

    public function test_store_data_is_never_used_when_general_settings_empty(): void
    {
        Storage::fake('public');
        $this->storePng('store/logo-toko.png');
        Setting::set('app_setup_completed', '1');
        Setting::set('store_name', 'Nama Toko Berbeda');
        Setting::set('store_logo', 'store/logo-toko.png');

        $manifest = json_decode($this->get('/manifest.webmanifest')->assertOk()->getContent(), true);
        $this->assertSame('Dikasir — Sistem Kasir untuk UMKM', $manifest['name']);
        $this->assertSame('Dikasir', $manifest['short_name']);
        $this->assertSame('/images/icon-192.png', $manifest['icons'][0]['src']);
        $this->assertSame('/images/maskable-512.png', $manifest['icons'][2]['src']);

        // Hanya head yang metadata; storeProfile di body adalah data bisnis.
        $html = explode('</head>', $this->get('/login')->assertOk()->getContent())[0];
        $this->assertStringContainsString('<title data-inertia>Dikasir</title>', $html);
        $this->assertStringContainsString('name="application-name" content="Dikasir"', $html);
        $this->assertStringContainsString('property="og:site_name" content="Dikasir"', $html);
        $this->assertStringContainsString('rel="apple-touch-icon" href="/apple-touch-icon.png"', $html);
        $this->assertStringNotContainsString('Nama Toko Berbeda', $html);
        $this->assertStringNotContainsString('logo-toko.png', $html);
    }

    public function test_general_settings_win_over_different_store_data(): void
    {
        Storage::fake('public');
        $this->storePng('store/logo-toko.png');
        $this->storePng('branding/logo-umum.png');
        $this->storePng('branding/favicon-umum.png');
        Setting::set('app_setup_completed', '1');
        Setting::set('store_name', 'Nama Toko Berbeda');
        Setting::set('store_logo', 'store/logo-toko.png');
        Setting::set('website_title', 'Judul Umum');
        Setting::set('web_logo', 'branding/logo-umum.png');
        Setting::set('favicon', 'branding/favicon-umum.png');

        $manifest = json_decode($this->get('/manifest.webmanifest')->assertOk()->getContent(), true);
        $this->assertSame('Judul Umum', $manifest['name']);
        $this->assertStringContainsString('/pwa-icon/192.png?v=', $manifest['icons'][0]['src']);

        $html = explode('</head>', $this->get('/login')->assertOk()->getContent())[0];
        $this->assertStringContainsString('<title data-inertia>Judul Umum</title>', $html);
        $this->assertStringContainsString('property="og:image" content="http://localhost/storage/branding/logo-umum.png"', $html);
        $this->assertStringContainsString('/storage/branding/favicon-umum.png', $html);
        $this->assertStringNotContainsString('Nama Toko Berbeda', $html);
        $this->assertStringNotContainsString('logo-toko.png', $html);
    }

    public function test_thermal_shift_and_docs_pages_use_general_settings_favicon(): void
    {
        Storage::fake('public');
        $this->storePng('branding/favicon-umum.png');
        Setting::set('website_title', 'Judul Umum');
        Setting::set('favicon', 'branding/favicon-umum.png');

        foreach (['transactions-access', 'cashier-shifts-access'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user = User::factory()->create();
        $user->givePermissionTo(['transactions-access', 'cashier-shifts-access']);

        $transaction = Transaction::create([
            'invoice' => 'TRX-FAVICON', 'cashier_id' => $user->id,
            'discount' => 0, 'grand_total' => 1000, 'cash' => 1000, 'change' => 0,
            'payment_method' => 'cash',
        ]);
        $shift = CashierShift::create([
            'user_id' => $user->id, 'opened_by' => $user->id,
            'opened_at' => now(), 'opening_cash' => 0, 'expected_cash' => 0,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        $pages = [
            route('pdf.transactions.thermal', $transaction->invoice),
            route('cashier-shifts.report', [$shift, 'x']),
            route('cashier-shifts.report', [$shift, 'z']),
        ];

        foreach ($pages as $url) {
            $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
            $head = explode('</head>', $html)[0];
            $this->assertStringContainsString('/storage/branding/favicon-umum.png', $head, $url);
            $this->assertStringContainsString('rel="manifest"', $head, $url);
            $this->assertStringContainsString('rel="apple-touch-icon"', $head, $url);
            $this->assertStringContainsString('Judul Umum', $head, $url);
            $this->assertStringNotContainsString('href="/favicon.ico"', $head, $url);
        }

        // Docs API Scramble memakai override view dengan sumber ikon
        // yang sama (render penuh docs terlalu berat untuk unit test).
        foreach (['docs', 'scalar'] as $view) {
            $blade = file_get_contents(resource_path("views/vendor/scramble/{$view}.blade.php"));
            $this->assertStringContainsString('iconLinksHtml()', $blade, $view);
            $this->assertStringNotContainsString('/favicon.ico', $blade, $view);
        }

        // Audit: tidak ada favicon hardcoded di halaman HTML mana pun;
        // semua lewat AppIdentity::iconLinksHtml().
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($views as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('rel="icon"', $blade, $file->getPathname());
            $this->assertStringNotContainsString('rel="apple-touch-icon"', $blade, $file->getPathname());
        }
    }

    public function test_thermal_and_shift_pages_fall_back_to_default_favicon_when_general_settings_empty(): void
    {
        foreach (['transactions-access', 'cashier-shifts-access'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        $user = User::factory()->create();
        $user->givePermissionTo(['transactions-access', 'cashier-shifts-access']);

        $transaction = Transaction::create([
            'invoice' => 'TRX-FAVICON-DEFAULT', 'cashier_id' => $user->id,
            'discount' => 0, 'grand_total' => 1000, 'cash' => 1000, 'change' => 0,
            'payment_method' => 'cash',
        ]);
        $shift = CashierShift::create([
            'user_id' => $user->id, 'opened_by' => $user->id,
            'opened_at' => now(), 'opening_cash' => 0, 'expected_cash' => 0,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        foreach ([route('pdf.transactions.thermal', $transaction->invoice), route('cashier-shifts.report', [$shift, 'x'])] as $url) {
            $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
            $head = explode('</head>', $html)[0];
            $this->assertStringContainsString('href="/favicon.ico"', $head, $url);
            $this->assertStringContainsString('rel="apple-touch-icon" href="/apple-touch-icon.png"', $head, $url);
            $this->assertStringContainsString('Dikasir', $head, $url);
        }
    }
}
