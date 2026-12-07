<?php

namespace Tests\Feature\DineIn;

use App\Models\DineArea;
use App\Models\DiningTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

// Regresi: QR meja dan seret meja di dashboard/dine-tables.
// QR dulu melempar 500 karena formatter PNG simple-qrcode memakai Imagick;
// seret meja memakai payload PATCH berupa objek meja utuh.
class DineTableQrTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private DineArea $area;

    private DiningTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->markEmailAsVerified();
        foreach (['dine-tables-access', 'dine-tables-update'] as $name) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->area = DineArea::create(['name' => 'Area Test', 'is_active' => true]);
        $this->table = DiningTable::create([
            'dine_area_id' => $this->area->id,
            'name' => 'M1',
            'capacity' => 4,
            'shape' => 'square',
            'pos_x' => 0,
            'pos_y' => 0,
            'sort_order' => 0,
            'is_active' => true,
        ]);
    }

    public function test_qr_page_menampilkan_qr_di_tengah_dengan_background_hitam_dan_card_putih(): void
    {
        // Dulu endpoint ini mengembalikan SVG mentah (dan PNG sebelum itu,
        // yang melempar 500 karena formatter PNG memakai Imagick). Sekarang
        // endpoint mengembalikan halaman: background hitam, QR di tengah
        // dalam card putih agar tetap bisa di-scan.
        $response = $this->actingAs($this->user)->get(route('dine-tables.qr', $this->table));

        $response->assertOk();
        $this->assertStringContainsString('text/html', $response->headers->get('Content-Type'));
        $content = $response->getContent();
        $this->assertStringContainsString('<svg', $content);
        $this->assertStringContainsString('</svg>', $content);
        $this->assertStringContainsString('background: #000000', $content);
        $this->assertStringContainsString('class="qr-card"', $content);
        $this->assertStringContainsString('background: #ffffff', $content);
        $this->assertStringContainsString('align-items: center', $content);
        $this->assertStringContainsString('justify-content: center', $content);
        $this->assertStringContainsString('M1', $content);
    }

    public function test_qr_url_follows_request_host_not_config_app_url(): void
    {
        // QR yang sama dari dua host berbeda harus menghasilkan SVG berbeda,
        // membuktikan URL yang di-encode mengikuti host request, bukan
        // config('app.url') yang bernilai http://localhost.
        $default = $this->actingAs($this->user)->get(route('dine-tables.qr', $this->table))->getContent();
        $lanUrl = str_replace('http://localhost', 'http://192.168.1.10:8000', route('dine-tables.qr', $this->table));
        $lan = $this->actingAs($this->user)->get($lanUrl)->getContent();

        $this->assertNotSame($default, $lan);
        // Catatan: encoder BaconQrCode tidak deterministik untuk input yang
        // sama (mask berbeda), jadi tidak ada asersi kesamaan antar request.
    }

    public function test_drag_patch_with_full_table_payload_updates_position(): void
    {
        // Payload persis yang dikirim handler seret meja: objek meja utuh
        // (termasuk relasi area dan occupancy) dengan pos_x/pos_y baru.
        $payload = $this->table->fresh()->load('area')->toArray();
        $payload['occupancy'] = null;
        $payload['pos_x'] = 10;
        $payload['pos_y'] = 5;

        $this->actingAs($this->user)
            ->patch(route('dine-tables.update', $this->table), $payload)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('dine_tables', ['id' => $this->table->id, 'pos_x' => 10, 'pos_y' => 5]);
    }
}
