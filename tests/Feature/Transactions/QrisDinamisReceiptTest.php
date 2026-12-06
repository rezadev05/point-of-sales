<?php

namespace Tests\Feature\Transactions;

use App\Enums\PaymentStatus;
use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payments\QrisGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class QrisDinamisReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const STATIC_QRIS = '00020101021126610014ID.CO.QRIS.WWW0118936009153000000000020967801234567890303UMI5204541453033605802ID5912TOKO CONTOH6007JAKARTA61051011062070703A0163041234';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close',
            'dashboard-access', 'payment-settings-access', 'payment-settings-update',
            'settings-qris-access', 'settings-qris-update', 'receipt-access', 'receipt-update',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    public function test_static_qris_converted_to_dynamic_with_amount(): void
    {
        $setting = PaymentSetting::create([
            'default_gateway' => 'qris',
            'qris_enabled' => true,
            'qris_string' => self::STATIC_QRIS,
        ]);
        $transaction = new Transaction(['invoice' => 'TRX-1', 'grand_total' => 15000]);

        $result = (new QrisGateway)->createPayment($transaction, $setting);

        $this->assertStringContainsString('010212', $result['qr_string']);
        $this->assertStringNotContainsString('010211', $result['qr_string']);
        $this->assertStringContainsString('5405150005802ID', $result['qr_string']);
        $this->assertNull(QrisGateway::validateStaticString(self::STATIC_QRIS));
        $this->assertNotNull(QrisGateway::validateStaticString('bukan-qris'));
    }

    public function test_web_checkout_manual_qris_dinamis_paid_immediately_with_qr_string(): void
    {
        $cashier = $this->createCashier();
        $this->openShiftFor($cashier);
        $product = $this->createProduct();

        PaymentSetting::create([
            'default_gateway' => 'qris',
            'qris_enabled' => true,
            'qris_string' => self::STATIC_QRIS,
        ]);

        Cart::create([
            'cashier_id' => $cashier->id,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => $product->sell_price,
        ]);

        $response = $this->actingAs($cashier)->post(route('transactions.store'), [
            'discount' => 0,
            'cash' => 0,
            'payment_gateway' => 'qris',
        ]);

        $transaction = Transaction::latest('id')->first();
        $response->assertRedirect(route('transactions.print', $transaction->invoice));
        $this->assertSame('qris', $transaction->payment_method);
        // Kayak kode lama: QRIS dinamis manual langsung lunas, tanpa callback.
        $this->assertSame(PaymentStatus::Paid, $transaction->payment_status);
        $this->assertStringContainsString('5405600005802ID', $transaction->qr_string);
    }

    public function test_payment_setting_qris_requires_permission_and_valid_static_string(): void
    {
        $admin = $this->userWith(['payment-settings-access', 'payment-settings-update', 'settings-qris-access', 'settings-qris-update']);
        $admin->markEmailAsVerified();

        $this->actingAs($admin)->put(route('settings.payments.update'), [
            'default_gateway' => 'qris',
            'current_password' => 'password',
            'qris_enabled' => true,
            'qris_string' => 'bukan-qris',
        ])->assertSessionHasErrors('qris_string');

        $this->actingAs($admin)->put(route('settings.payments.update'), [
            'default_gateway' => 'qris',
            'current_password' => 'password',
            'qris_enabled' => true,
            'qris_string' => self::STATIC_QRIS,
            'bank_transfer_enabled' => false,
            'midtrans_enabled' => false,
            'midtrans_server_key' => null,
            'midtrans_client_key' => null,
            'midtrans_production' => false,
            'xendit_enabled' => false,
            'xendit_secret_key' => null,
            'xendit_public_key' => null,
            'xendit_callback_token' => null,
            'xendit_production' => false,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(PaymentSetting::first()->isGatewayReady(PaymentSetting::GATEWAY_QRIS));

        $noQrisPerm = $this->userWith(['payment-settings-access', 'payment-settings-update']);
        $noQrisPerm->markEmailAsVerified();
        $this->actingAs($noQrisPerm)->put(route('settings.payments.update'), [
            'default_gateway' => 'cash',
            'current_password' => 'password',
            'qris_enabled' => false,
            'qris_string' => self::STATIC_QRIS,
        ])->assertForbidden();
    }

    public function test_receipt_display_settings_saved_and_shared(): void
    {
        $admin = $this->userWith(['dashboard-access', 'receipt-access', 'receipt-update']);
        $admin->markEmailAsVerified();

        $this->actingAs($admin)->post(route('settings.printer.update'), [
            'printer_paper_size' => '58mm',
            'printer_auto_print' => false,
            'receipt_header_text' => 'Selamat datang',
            'receipt_footer_text' => 'Terima kasih sudah belanja',
            'receipt_show_logo' => false,
            'receipt_show_outlet_phone' => false,
        ])->assertSessionHasNoErrors();

        // Teks header lama tidak lagi diterima/dipakai.
        $this->assertNull(Setting::get('receipt_header_text'));
        $this->assertFalse(Setting::getBool('receipt_show_outlet_phone', true));
        $this->assertSame('Terima kasih sudah belanja', Setting::get('receipt_footer_text'));
        $this->assertFalse(Setting::getBool('receipt_show_logo', true));

        $this->actingAs($admin)->get(route('settings.printer'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Settings/Printer')
                ->where('settings.receipt_show_outlet_phone', false)
                ->where('receiptSettings.footerText', 'Terima kasih sudah belanja')
                ->where('receiptSettings.showLogo', false));

        $noPerm = $this->userWith(['dashboard-access']);
        $noPerm->markEmailAsVerified();
        $this->actingAs($noPerm)->post(route('settings.printer.update'), [
            'printer_paper_size' => '80mm',
            'receipt_footer_text' => 'Diubah tanpa izin',
        ])->assertForbidden();
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function createCashier(): User
    {
        return $this->userWith([
            'transactions-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close',
        ]);
    }

    private function openShiftFor(User $cashier): CashierShift
    {
        return CashierShift::create([
            'user_id' => $cashier->id,
            'opened_by' => $cashier->id,
            'opened_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'status' => 'open',
        ]);
    }

    private function createProduct(): Product
    {
        $category = Category::create([
            'name' => 'Sembako QRIS Dinamis',
            'description' => 'Kategori pengujian',
            'image' => 'category.png',
        ]);

        return Product::create([
            'category_id' => $category->id,
            'image' => 'product.png',
            'barcode' => 'BRCD-'.Str::upper(Str::random(10)),
            'title' => 'Produk QRIS Dinamis',
            'description' => 'Deskripsi produk uji.',
            'buy_price' => 45000,
            'sell_price' => 60000,
            'stock' => 25,
            'tax_rate' => 0,
        ]);
    }
}
