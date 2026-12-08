<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WhatsappConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.service_url' => null,
            'services.whatsapp.service_token' => null,
        ]);
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    public function test_start_reports_unreachable_service_with_default_address(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->postJson(route('settings.whatsapp.start'))
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'tidak terjangkau')
                && str_contains($message, 'http://127.0.0.1:3001'));
    }

    public function test_start_reports_missing_service_token(): void
    {
        Http::fake(['*/start' => Http::response(
            ['status' => false, 'reason' => 'service token not configured'],
            503
        )]);

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->postJson(route('settings.whatsapp.start'))
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'WA_SERVICE_TOKEN'));
    }

    public function test_start_reports_chrome_not_found_with_service_message(): void
    {
        Http::fake(['*/start' => Http::response(
            [
                'status' => false,
                'reason' => 'chrome not found',
                'message' => 'Chrome tidak ditemukan, jadi WhatsApp belum bisa dihubungkan. Pasang Google Chrome atau Microsoft Edge.',
            ],
            503
        )]);

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->postJson(route('settings.whatsapp.start'))
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'Chrome tidak ditemukan')
                && str_contains($message, 'Microsoft Edge'));
    }

    public function test_start_success_returns_status_true(): void
    {
        Http::fake(['*/start' => Http::response(['status' => true, 'message' => 'starting'])]);

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->postJson(route('settings.whatsapp.start'))
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_inertia_request_to_start_redirects_back_with_flash_instead_of_plain_json(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->from(route('settings.whatsapp'))
            ->post(route('settings.whatsapp.start'), [], ['X-Inertia' => 'true'])
            ->assertRedirect(route('settings.whatsapp'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'tidak terjangkau'));
    }

    public function test_status_connected_and_token_mismatch_messages(): void
    {
        Http::fake(['*/status' => Http::response([
            'connected' => true,
            'phone' => '6281234567890',
            'qr' => null,
            'starting' => false,
        ])]);

        $this->actingAs($this->userWith(['whatsapp-settings-access']))
            ->getJson(route('settings.whatsapp.status'))
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('phone', '6281234567890')
            ->assertJsonPath('error', null);
    }

    public function test_status_token_mismatch_message(): void
    {
        Http::fake(['*/status' => Http::response(['status' => false, 'reason' => 'unauthorized'], 401)]);

        $this->actingAs($this->userWith(['whatsapp-settings-access']))
            ->getJson(route('settings.whatsapp.status'))
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('error', fn ($message) => str_contains($message, 'tidak cocok'));
    }

    public function test_test_message_reports_not_connected(): void
    {
        Http::fake(['*/send' => Http::response(['status' => false, 'reason' => 'not connected'], 400)]);

        $this->actingAs($this->userWith(['whatsapp-settings-update']))
            ->postJson(route('settings.whatsapp.test'), ['target' => '081234567890'])
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'belum terhubung'));
    }

    public function test_service_url_normalizes_saved_address_without_scheme(): void
    {
        Setting::set('wa_service_url', '127.0.0.1:3001/');

        $this->assertSame('http://127.0.0.1:3001', app(WhatsAppService::class)->serviceUrl());
    }

    public function test_whatsapp_page_shows_effective_url_and_status_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->actingAs($this->userWith(['whatsapp-settings-access']))
            ->get(route('settings.whatsapp'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Settings/Whatsapp')
                ->where('settings.wa_service_url', 'http://127.0.0.1:3001')
                ->where('waStatus.connected', false)
                ->where('waStatus.error', fn ($message) => str_contains($message, 'tidak terjangkau')));
    }
}
