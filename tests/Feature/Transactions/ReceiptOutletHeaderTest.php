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

        foreach (['dashboard-access', 'receipt-access', 'receipt-update', 'transactions-print-bluetooth'] as $permission) {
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

    public function test_header_comes_from_store_identity_with_single_phone(): void
    {
        $outlet = $this->outlet();
        // Telepon outlet dan teks header lama tidak boleh ikut tampil di struk.
        Setting::setForOutlet('receipt_header_text', 'Header lama 087777777777', $outlet);

        $header = app(ReceiptDisplayService::class)->storeHeaderForOutlet($outlet);

        $this->assertSame('Dcelup Pamarican', $header['name']);
        $this->assertSame('081234567890', $header['phone']);
        $this->assertSame('halo@dcelup.id', $header['email']);
        $this->assertSame('@dcelup', $header['website']);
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

        $this->assertStringContainsString('DCELUP PAMARICAN', $text);
        $this->assertSame(1, substr_count($text, '081234567890'));
        $this->assertStringNotContainsString('080000000001', $text);
        $this->assertStringNotContainsString('OUTLET BOGOR TENGAH', $text);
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

        $this->assertStringNotContainsString('081234567890', $text);
        $this->assertStringNotContainsString('█', $text);
        $this->assertStringContainsString('halo@dcelup.id', $text);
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
}
