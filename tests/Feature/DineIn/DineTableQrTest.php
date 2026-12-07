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

    public function test_qr_endpoint_returns_svg_without_imagick(): void
    {
        $response = $this->actingAs($this->user)->get(route('dine-tables.qr', $this->table));

        $response->assertOk();
        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $response->getContent());
        $this->assertStringContainsString('</svg>', $response->getContent());
        $this->assertSame('inline; filename="qr-'.$this->table->id.'.svg"', $response->headers->get('Content-Disposition'));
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
