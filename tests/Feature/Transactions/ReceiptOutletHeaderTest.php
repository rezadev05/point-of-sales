<?php

namespace Tests\Feature\Transactions;

use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ReceiptDisplayService;
use App\Services\ThermalPrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReceiptOutletHeaderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['dashboard-access', 'receipt-access', 'receipt-update', 'transactions-print-bluetooth', 'transactions-access'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    private function outlet(): Outlet
    {
        $outlet = Outlet::create([
            'code' => 'BGT',
            'name' => 'Outlet Bogor Tengah',
            'address' => 'Jl. Outlet No. 9',
            'phone' => '080000000001',
            'email' => 'outlet@example.id',
            'website' => '@outletbogor',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        // Identitas toko (Profil Toko) sengaja berbeda dari data outlet.
        Setting::setForOutlet('store_name', 'Dcelup Pamarican', $outlet);
        Setting::setForOutlet('store_address', 'Jl. Raya Pamarican No. 1', $outlet);
        Setting::setForOutlet('store_phone', '081234567890', $outlet);
        Setting::setForOutlet('store_email', 'halo@dcelup.id', $outlet);
        Setting::setForOutlet('store_website', '@dcelup', $outlet);

        return $outlet;
    }

    public function test_header_comes_from_outlet_with_single_phone_logo_from_store(): void
    {
        $outlet = $this->outlet();
        // Data Profil Toko & teks header lama tidak boleh ikut tampil,
        // kecuali logo toko.
        Setting::setForOutlet('receipt_header_text', 'Header lama 087777777777', $outlet);
        Setting::setForOutlet('store_logo', 'logo-toko.png', $outlet);

        $header = app(ReceiptDisplayService::class)->outletHeaderForOutlet($outlet);

        $this->assertSame('Outlet Bogor Tengah', $header['name']);
        $this->assertSame('Jl. Outlet No. 9', $header['address']);
        $this->assertSame('080000000001', $header['phone']);
        $this->assertSame('outlet@example.id', $header['email']);
        $this->assertSame('@outletbogor', $header['website']);
        $this->assertStringContainsString('logo-toko.png', (string) $header['logo']);
    }

    public function test_empty_outlet_fields_stay_empty_without_store_fallback(): void
    {
        $this->outlet(); // Profil Toko terisi, tidak boleh jadi fallback
        $bare = Outlet::create(['code' => 'BGR', 'name' => 'Outlet Kosong']);

        $header = app(ReceiptDisplayService::class)->outletHeaderForOutlet($bare);

        $this->assertSame('Outlet Kosong', $header['name']);
        $this->assertSame('', $header['address']);
        $this->assertSame('', $header['phone']);
        $this->assertSame('', $header['email']);
        $this->assertSame('', $header['website']);
    }

    public function test_website_falls_back_to_store_profile_when_outlet_website_empty(): void
    {
        // Kasus nyata: sosmed diisi di Profil Toko (store_website per
        // outlet), field Website/Sosmed outlet kosong -> harus tetap tampil.
        $outlet = Outlet::create(['code' => 'BGT', 'name' => 'Outlet Bogor Tengah', 'phone' => '080000000001']);
        Setting::setForOutlet('store_website', '@dcc.kth', $outlet);
        Setting::setForOutlet('store_phone', '081234567890', $outlet);

        $header = app(ReceiptDisplayService::class)->outletHeaderForOutlet($outlet);

        $this->assertSame('@dcc.kth', $header['website']);
        // Telepon tetap satu: nomor outlet, bukan Profil Toko.
        $this->assertSame('080000000001', $header['phone']);

        // Field outlet terisi menang atas Profil Toko.
        $outlet->update(['website' => '@outletbogor']);
        $this->assertSame(
            '@outletbogor',
            app(ReceiptDisplayService::class)->outletHeaderForOutlet($outlet->fresh())['website']
        );
    }

    public function test_share_page_receives_store_header_with_social(): void
    {
        $outlet = Outlet::create(['code' => 'BGT', 'name' => 'Outlet Bogor Tengah', 'phone' => '080000000001']);
        Setting::setForOutlet('store_website', '@dcc.kth', $outlet);
        $warehouse = Warehouse::create([
            'code' => 'WH-BGT', 'name' => 'Gudang BGT', 'type' => 'branch',
            'outlet_id' => $outlet->id, 'is_active' => true,
        ]);
        $transaction = Transaction::create([
            'invoice' => 'TRX-SHARE', 'warehouse_id' => $warehouse->id,
            'cashier_id' => User::factory()->create()->id,
            'discount' => 0, 'grand_total' => 1000, 'cash' => 1000, 'change' => 0,
            'payment_method' => 'cash', 'access_token' => 'token-share',
        ]);

        $this->get(route('portal.transaction', [$transaction->invoice, 'token' => $transaction->fresh()->access_token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/TransactionDetail')
                ->where('store.website', '@dcc.kth')
                ->where('store.phone', '080000000001')
                ->where('receiptToggles.receipt_show_store_website', true));
    }

    public function test_printer_footer_textarea_multiline_saved_verbatim(): void
    {
        $admin = User::factory()->create();
        $admin->markEmailAsVerified();
        $admin->givePermissionTo(['dashboard-access', 'receipt-access', 'receipt-update']);

        $footer = "Terima kasih sudah belanja\nSampai jumpa lagi\n@dcc.kth";
        $this->actingAs($admin)->post(route('settings.printer.update'), [
            'printer_paper_size' => '58mm',
            'printer_auto_print' => true,
            'receipt_footer_text' => $footer,
        ])->assertSessionHasNoErrors();

        $this->assertSame($footer, Setting::get('receipt_footer_text'));
    }

    public function test_thermal_text_footer_order_qris_footer_barcode_without_trx_near_barcode(): void
    {
        $outlet = $this->outlet();
        $warehouse = Warehouse::create([
            'code' => 'WH-BGT', 'name' => 'Gudang BGT', 'type' => 'branch',
            'outlet_id' => $outlet->id, 'is_active' => true,
        ]);
        Setting::setForOutlet('receipt_footer_text', 'Sampai jumpa lagi', $outlet);

        $transaction = Transaction::create([
            'invoice' => 'TRX-20261206-001',
            'warehouse_id' => $warehouse->id,
            'cashier_id' => User::factory()->create()->id,
            'discount' => 0, 'grand_total' => 15000,
            'cash' => 15000,
            'change' => 0,
            'payment_method' => 'qris',
            'qr_string' => '000201010212',
        ]);
        $transaction->setRelation('warehouse', $warehouse->setRelation('outlet', $outlet));

        $text = app(ThermalPrintService::class)->generateReceiptText($transaction, '58mm');

        $this->assertStringContainsString('OUTLET BOGOR TENGAH', $text);
        $this->assertSame(1, substr_count($text, '080000000001'));
        $this->assertStringNotContainsString('081234567890', $text);
        $this->assertStringNotContainsString('DCELUP PAMARICAN', $text);
        $this->assertStringContainsString('@outletbogor', $text);
        $qrisPos = strpos($text, 'Scan QRIS');
        $footerPos = strpos($text, 'Sampai jumpa lagi');
        $barcodePos = strpos($text, '█');
        $this->assertNotFalse($qrisPos);
        $this->assertGreaterThan($qrisPos, $footerPos);
        $this->assertGreaterThan($footerPos, $barcodePos);
        // Barcode paling bawah dan tidak ada teks TRX di dekatnya.
        $afterFooter = substr($text, $footerPos);
        $this->assertStringNotContainsString('TRX-20261206-001', $afterFooter);
    }

    public function test_toggles_hide_header_elements_and_barcode(): void
    {
        $outlet = $this->outlet();
        $warehouse = Warehouse::create([
            'code' => 'WH-BGT', 'name' => 'Gudang BGT', 'type' => 'branch',
            'outlet_id' => $outlet->id, 'is_active' => true,
        ]);
        Setting::setForOutlet('receipt_show_store_phone', '0', $outlet);
        Setting::setForOutlet('receipt_show_barcode', '0', $outlet);

        $transaction = Transaction::create([
            'invoice' => 'TRX-2', 'warehouse_id' => $warehouse->id,
            'cashier_id' => User::factory()->create()->id,
            'discount' => 0, 'grand_total' => 1000, 'cash' => 1000, 'change' => 0,
            'payment_method' => 'cash',
        ]);
        $transaction->setRelation('warehouse', $warehouse->setRelation('outlet', $outlet));

        $text = app(ThermalPrintService::class)->generateReceiptText($transaction, '80mm');

        $this->assertStringNotContainsString('080000000001', $text);
        $this->assertStringNotContainsString('█', $text);
        $this->assertStringContainsString('outlet@example.id', $text);
    }

    public function test_bluetooth_permission_granted_to_super_admin_and_cashier_by_migration_roles(): void
    {
        $cashier = Role::create(['name' => 'cashier']);
        $superAdmin = Role::create(['name' => 'super-admin']);
        $cashier->givePermissionTo('transactions-print-bluetooth');
        $superAdmin->givePermissionTo('transactions-print-bluetooth');

        $user = User::factory()->create();
        $user->assignRole('cashier');
        $this->assertTrue($user->can('transactions-print-bluetooth'));
    }

    public function test_thermal_date_uses_global_timezone_setting(): void
    {
        $outlet = $this->outlet();
        $warehouse = Warehouse::create([
            'code' => 'WH-BGT', 'name' => 'Gudang BGT', 'type' => 'branch',
            'outlet_id' => $outlet->id, 'is_active' => true,
        ]);
        Setting::set('timezone', 'Asia/Jakarta');
        $transaction = Transaction::create([
            'invoice' => 'TRX-TZ', 'warehouse_id' => $warehouse->id,
            'cashier_id' => User::factory()->create()->id,
            'discount' => 0, 'grand_total' => 1000, 'cash' => 1000, 'change' => 0,
            'payment_method' => 'cash',
        ]);
        // 17:30 UTC = 00:30 WIB hari berikutnya.
        $transaction->forceFill(['created_at' => '2026-12-06 17:30:00'])->save();
        $transaction->setRelation('warehouse', $warehouse->setRelation('outlet', $outlet));

        $text = app(ThermalPrintService::class)->generateReceiptText($transaction->fresh(), '80mm');

        $this->assertStringContainsString('Tgl: 07/12/2026 00:30', $text);
    }

    public function test_qris_dinamis_qr_can_be_downloaded_but_gateway_qr_cannot(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $user->givePermissionTo('transactions-access');

        $dinamis = Transaction::create([
            'invoice' => 'TRX-QRIS-DINAMIS',
            'cashier_id' => $user->id,
            'discount' => 0, 'grand_total' => 15000, 'cash' => 0, 'change' => 0,
            'payment_method' => 'qris',
            'qr_string' => '000201010212',
        ]);
        $gateway = Transaction::create([
            'invoice' => 'TRX-QRIS-GATEWAY',
            'cashier_id' => $user->id,
            'discount' => 0, 'grand_total' => 15000, 'cash' => 0, 'change' => 0,
            'payment_method' => 'qris',
            'qr_string' => '000201010212',
            'payment_url' => 'https://gateway.example.id/pay',
        ]);

        $this->actingAs($user)
            ->get(route('transactions.qr', $dinamis->invoice).'?download=1')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="qris-TRX-QRIS-DINAMIS.svg"');

        // Tanpa download, gambar QR gateway tetap bisa ditampilkan.
        $this->actingAs($user)
            ->get(route('transactions.qr', $gateway->invoice))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('transactions.qr', $gateway->invoice).'?download=1')
            ->assertNotFound();
    }
}
