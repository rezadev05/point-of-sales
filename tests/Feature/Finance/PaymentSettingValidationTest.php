<?php

namespace Tests\Feature\Finance;

use App\Models\PaymentSetting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentSettingValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
    }

    private function apiAsAdmin(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
    }

    public function test_web_payment_setting_requires_default_gateway(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), ['current_password' => 'password'])
            ->assertSessionHasErrors('default_gateway');
    }

    public function test_web_payment_setting_rejects_unknown_gateway(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'paypal',
                'current_password' => 'password',
            ])
            ->assertSessionHasErrors('default_gateway');
    }

    public function test_web_payment_setting_requires_midtrans_keys_when_enabled(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'midtrans',
                'current_password' => 'password',
                'midtrans_enabled' => true,
                'midtrans_server_key' => null,
                'midtrans_client_key' => null,
                'xendit_enabled' => false,
                'xendit_secret_key' => null,
                'xendit_public_key' => null,
                'xendit_callback_token' => null,
            ])
            ->assertSessionHasErrors('midtrans_server_key');
    }

    public function test_web_payment_setting_requires_xendit_secret_when_enabled(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'xendit',
                'current_password' => 'password',
                'midtrans_enabled' => false,
                'midtrans_server_key' => null,
                'midtrans_client_key' => null,
                'xendit_enabled' => true,
                'xendit_secret_key' => null,
                'xendit_public_key' => null,
                'xendit_callback_token' => null,
            ])
            ->assertSessionHasErrors('xendit_secret_key');
    }

    public function test_web_payment_setting_default_gateway_must_be_active(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'midtrans',
                'current_password' => 'password',
                'midtrans_enabled' => false,
                'midtrans_server_key' => null,
                'midtrans_client_key' => null,
                'xendit_enabled' => false,
                'xendit_secret_key' => null,
                'xendit_public_key' => null,
                'xendit_callback_token' => null,
            ])
            ->assertSessionHasErrors('default_gateway');
    }

    public function test_web_payment_setting_saved_in_single_submit_with_current_password(): void
    {
        // Tanpa sesi password-confirmation sebelumnya: konfigurasi + password
        // dialog dikirim sekali dan langsung tersimpan (regresi bug simpan
        // dua kali karena redirect step_up membuang payload form).
        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'qris',
                'current_password' => 'password',
                'bank_transfer_enabled' => true,
                'qris_enabled' => true,
                'qris_string' => '00020101021126610014ID.CO.QRIS.WWW0118936009153000000000020967801234567890303UMI5204541453033605802ID5912TOKO CONTOH6007JAKARTA61051011062070703A0163041234',
                'midtrans_enabled' => false,
                'xendit_enabled' => false,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Konfigurasi payment gateway berhasil disimpan.')
            ->assertRedirect(route('settings.payments.edit'));

        $setting = PaymentSetting::firstOrFail();
        $this->assertSame('qris', $setting->default_gateway);
        $this->assertTrue((bool) $setting->bank_transfer_enabled);
        $this->assertTrue((bool) $setting->qris_enabled);
        $this->assertNotEmpty($setting->qris_string);
    }

    public function test_web_payment_setting_page_receives_save_flash_for_toast(): void
    {
        $this->actingAs($this->admin)
            ->withSession(['success' => 'Konfigurasi payment gateway berhasil disimpan.'])
            ->get(route('settings.payments.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Settings/Payment')
                ->where('flash.success', 'Konfigurasi payment gateway berhasil disimpan.')
                ->where('flash.error', null));
    }

    public function test_web_payment_setting_rejects_wrong_or_missing_current_password(): void
    {
        PaymentSetting::create([
            'default_gateway' => 'cash',
            'bank_transfer_enabled' => false,
        ]);

        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'cash',
                'current_password' => 'password-salah',
                'bank_transfer_enabled' => true,
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertNull(session('_old_input.current_password'));
        $this->assertFalse((bool) PaymentSetting::firstOrFail()->bank_transfer_enabled);

        $this->actingAs($this->admin)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'cash',
                'bank_transfer_enabled' => true,
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertFalse((bool) PaymentSetting::firstOrFail()->bank_transfer_enabled);
    }

    public function test_web_payment_setting_update_requires_permission_even_with_current_password(): void
    {
        PaymentSetting::create([
            'default_gateway' => 'cash',
            'bank_transfer_enabled' => false,
        ]);

        $user = User::factory()->create();
        $user->markEmailAsVerified();

        $this->actingAs($user)
            ->put(route('settings.payments.update'), [
                'default_gateway' => 'cash',
                'current_password' => 'password',
                'bank_transfer_enabled' => true,
            ])
            ->assertForbidden();

        $this->assertFalse((bool) PaymentSetting::firstOrFail()->bank_transfer_enabled);
    }

    public function test_api_payment_setting_requires_default_gateway(): void
    {
        $this->apiAsAdmin();

        $this->putJson('/api/v1/settings/payments', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_gateway');
    }

    public function test_api_payment_setting_rejects_unknown_gateway(): void
    {
        $this->apiAsAdmin();

        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'paypal',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_gateway');
    }

    public function test_api_payment_setting_requires_midtrans_keys_when_enabled(): void
    {
        $this->apiAsAdmin();

        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'midtrans',
            'midtrans_enabled' => true,
            'xendit_enabled' => false,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('midtrans_server_key');
    }

    public function test_api_payment_setting_requires_xendit_secret_when_enabled(): void
    {
        $this->apiAsAdmin();

        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'xendit',
            'midtrans_enabled' => false,
            'xendit_enabled' => true,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('xendit_secret_key');
    }

    public function test_api_payment_setting_does_not_echo_submitted_secret_on_error(): void
    {
        $this->apiAsAdmin();

        $response = $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'midtrans',
            'midtrans_enabled' => true,
            'midtrans_server_key' => 'super-secret-server-key',
            'midtrans_client_key' => '',
            'xendit_enabled' => false,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('midtrans_server_key')
            ->assertDontSee('super-secret-server-key', false);
    }

    public function test_api_payment_setting_keeps_encrypted_cast_for_secrets(): void
    {
        $this->apiAsAdmin();

        $this->putJson('/api/v1/settings/payments', [
            'default_gateway' => 'midtrans',
            'midtrans_enabled' => true,
            'midtrans_server_key' => 'server-secret-value',
            'midtrans_client_key' => 'client-key-value',
            'midtrans_production' => false,
            'xendit_enabled' => false,
        ])
            ->assertOk()
            ->assertDontSee('server-secret-value', false);

        $setting = PaymentSetting::firstOrFail();
        $raw = DB::table('payment_settings')->where('id', $setting->id)->value('midtrans_server_key');

        $this->assertSame('server-secret-value', $setting->midtrans_server_key);
        $this->assertNotSame('server-secret-value', $raw);
    }
}
