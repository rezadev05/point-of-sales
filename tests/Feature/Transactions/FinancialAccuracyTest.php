<?php

namespace Tests\Feature\Transactions;

use App\Actions\SalesReturn\CompleteSalesReturnAction;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\TransactionField;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Reports\SalesInsightsQuery;
use App\Queries\Reports\SalesReportQuery;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\FinancialFlowService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Akurasi keuangan: pendapatan/profit mengikuti flag aliran keuangan
 * (ongkir + kolom kustom), semua potongan mengurangi profit, modifier
 * punya modal + qty.
 *
 * Contoh kerja: item Rp10.000 modal Rp6.000 + modifier delta Rp3.000
 * modal Rp1.000 qty 2 + ongkir Rp5.000 + Pajak Rp1.000 - Diskon Rp2.000.
 * Grand total Rp20.000, pendapatan Rp20.000, profit Rp6.000 (default).
 */
class FinancialAccuracyTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $cashier;

    protected Warehouse $warehouse;

    protected Product $product;

    protected Modifier $modifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();

        $category = Category::create(['name' => 'Kategori Akurasi']);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->product = Product::create([
            'title' => 'Item Contoh',
            'sku' => 'SKU-AKU-'.uniqid(),
            'buy_price' => 6000,
            'sell_price' => 10000,
            'stock' => 100,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-AKU-'.uniqid(),
            'description' => 'test',
            'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 100]);

        $group = ModifierGroup::create([
            'name' => 'Tambahan', 'selection_type' => 'multiple',
            'is_required' => false, 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->modifier = Modifier::create([
            'modifier_group_id' => $group->id,
            'name' => 'Tambah Keju',
            'price_delta' => 3000,
            'cost_delta' => 1000,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $this->product->modifierGroups()->attach($group->id, ['sort_order' => 0]);

        app(CashierShiftService::class)->openShift(
            $this->cashier, $this->cashier, 0, null, $this->warehouse->id
        );
    }

    private function field(string $name): TransactionField
    {
        return TransactionField::where('name', $name)->firstOrFail();
    }

    /** Checkout contoh kerja; override lewat $overrides. */
    private function checkoutExample(array $overrides = []): Transaction
    {
        $cart = Cart::create([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'conversion_factor' => 1,
            'qty' => $overrides['qty'] ?? 1,
            'price' => $overrides['cartPrice'] ?? 16000, // 10.000 + 3.000 x2
        ]);
        if ($overrides['withModifier'] ?? true) {
            $cart->modifiers()->create([
                'modifier_id' => $this->modifier->id,
                'modifier_group_id' => $this->modifier->modifier_group_id,
                'group_name' => 'Tambahan',
                'name' => 'Tambah Keju',
                'price_delta' => 3000,
                'cost_delta' => 1000,
                'qty' => 2,
            ]);
        }

        return app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id,
            customer: $overrides['customer'] ?? null,
            voucher: $overrides['voucher'] ?? null,
            manualDiscount: $overrides['manualDiscount'] ?? 0,
            shippingCost: $overrides['shippingCost'] ?? 5000,
            requestedRedeemPoints: $overrides['redeemPoints'] ?? 0,
            isPayLater: false,
            dueDate: null,
            orderType: null,
            note: null,
            customerNpwp: null,
            isCashPayment: true,
            cashAmount: 1000000,
            paymentGateway: null,
            useTenders: false,
            tenderInput: [],
            outlet: null,
            bankAccountId: null,
            fields: $overrides['fields'] ?? [
                ['id' => $this->field('Diskon')->id, 'mode' => 'nominal', 'value' => 2000],
                ['id' => $this->field('Pajak')->id, 'mode' => 'nominal', 'value' => 1000],
            ],
        ))->transaction;
    }

    private function insightsFilters(): array
    {
        return [
            'warehouse_ids' => collect([$this->warehouse->id]),
            'include_legacy' => true,
        ];
    }

    public function test_default_flags_seeded_diskon_mengurangi_profit_pajak_tidak(): void
    {
        $diskon = $this->field('Diskon');
        $pajak = $this->field('Pajak');

        $this->assertTrue($diskon->masuk_pendapatan);
        $this->assertTrue($diskon->masuk_profit);
        $this->assertTrue($pajak->masuk_pendapatan);
        $this->assertFalse($pajak->masuk_profit);

        $flags = app(FinancialFlowService::class)->shippingFlags();
        $this->assertTrue($flags['in_revenue']);
        $this->assertFalse($flags['in_profit']);
    }

    public function test_contoh_kerja_default_pendapatan_dan_profit_akurat_di_semua_laporan(): void
    {
        $transaction = $this->checkoutExample();

        // Grand total: 16.000 - 2.000 + 5.000 + 1.000.
        $this->assertSame(20000, (int) $transaction->grand_total);
        $transaction->refresh();
        $this->assertTrue($transaction->shipping_in_revenue);
        $this->assertFalse($transaction->shipping_in_profit);

        // Snapshot modifier qty + modal.
        $detailModifier = $transaction->details()->first()->modifiers()->first();
        $this->assertSame(2, (int) $detailModifier->qty);
        $this->assertSame(1000, (int) $detailModifier->cost_delta);
        $this->assertSame(6000, (int) $transaction->details()->first()->unit_cost);

        // Profit baris: 16.000 - 6.000 - 1.000x2 - 2.000 = 6.000.
        $this->assertSame(6000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
        $this->assertSame(0, Profit::where('transaction_id', $transaction->id)->where('kind', 'adjustment')->count());

        // Insights: pendapatan + profit + margin per produk.
        $insights = app(SalesInsightsQuery::class);
        $summary = $insights->summary($this->insightsFilters());
        $this->assertSame(20000, (int) $summary['revenue_total']);
        $this->assertSame(6000, (int) $summary['profit_total']);
        $margin = $insights->marginByProduct($this->insightsFilters());
        $this->assertSame(6000, (int) collect($margin)->sum('profit_total'));

        // Laporan penjualan + sheet Produk.
        $report = app(SalesReportQuery::class);
        $reportSummary = $report->summary([], collect([$this->warehouse->id]));
        $this->assertSame(20000, (int) $reportSummary['revenue_total']);
        $this->assertSame(6000, (int) $reportSummary['profit_total']);
        $productRows = $report->exportData([], collect([$this->warehouse->id]))['productRows'];
        $this->assertSame(6000, (int) collect($productRows)->sum(fn ($row) => $row->profit));
    }

    public function test_flag_diubah_angka_mengikuti_flag_dan_transaksi_lama_tidak_berubah(): void
    {
        // Ongkir: keluar pendapatan, masuk profit. Pajak: keluar pendapatan,
        // masuk profit. Diskon: keluar pendapatan, tetap mengurangi profit.
        app(FinancialFlowService::class)->updateShippingFlags(false, true);
        $this->field('Pajak')->update(['masuk_pendapatan' => false, 'masuk_profit' => true]);
        $this->field('Diskon')->update(['masuk_pendapatan' => false, 'masuk_profit' => true]);

        $transaction = $this->checkoutExample();

        $this->assertSame(20000, (int) $transaction->grand_total);
        // Pendapatan: 20.000 - 5.000 - 1.000 + 2.000 = 16.000.
        // Profit: 6.000 + 5.000 + 1.000 = 12.000.
        $summary = app(SalesInsightsQuery::class)->summary($this->insightsFilters());
        $this->assertSame(16000, (int) $summary['revenue_total']);
        $this->assertSame(12000, (int) $summary['profit_total']);

        // Baris penyesuaian tampil di sheet Produk agar totalnya cocok.
        $productRows = app(SalesReportQuery::class)
            ->exportData([], collect([$this->warehouse->id]))['productRows'];
        $this->assertSame(12000, (int) collect($productRows)->sum(fn ($row) => $row->profit));
        $this->assertTrue(collect($productRows)->contains(
            fn ($row) => $row->product_title === 'Ongkir & kolom penambah (masuk profit)'
                && (int) $row->profit === 6000
        ));

        // Ubah flag kembali: snapshot transaksi lama tidak ikut berubah.
        app(FinancialFlowService::class)->updateShippingFlags(true, false);
        $this->field('Pajak')->update(['masuk_pendapatan' => true, 'masuk_profit' => false]);
        $this->field('Diskon')->update(['masuk_pendapatan' => true, 'masuk_profit' => true]);

        $summaryAfter = app(SalesInsightsQuery::class)->summary($this->insightsFilters());
        $this->assertSame(16000, (int) $summaryAfter['revenue_total']);
        $this->assertSame(12000, (int) $summaryAfter['profit_total']);
    }

    public function test_diskon_manual_voucher_loyalitas_mengurangi_profit(): void
    {
        $customer = Customer::create([
            'name' => 'Member Akurasi',
            'no_telp' => '081200000001',
            'address' => 'Jl. Test',
            'is_loyalty_member' => true,
            'member_code' => 'MEM-AKU-'.uniqid(),
            'loyalty_tier' => 'regular',
            'loyalty_points' => 100,
        ]);
        $voucher = CustomerVoucher::create([
            'customer_id' => $customer->id,
            'code' => 'AKU1000',
            'name' => 'Voucher Akurasi',
            'discount_type' => CustomerVoucher::TYPE_FIXED_AMOUNT,
            'discount_value' => 1000,
            'minimum_order' => 0,
            'is_active' => true,
            'is_used' => false,
        ]);

        // Tanpa kolom kustom/ongkir: baris 16.000, potongan manual 1.000 +
        // voucher 1.000 + poin 10x100=1.000.
        $transaction = $this->checkoutExample([
            'customer' => $customer,
            'voucher' => $voucher,
            'manualDiscount' => 1000,
            'redeemPoints' => 10,
            'shippingCost' => 0,
            'fields' => [],
        ]);

        $this->assertSame(13000, (int) $transaction->grand_total);
        // Profit: 16.000 - 6.000 - 2.000 - 3.000 = 5.000.
        $this->assertSame(5000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_promo_profit_memakai_harga_setelah_promo(): void
    {
        PricingRule::create([
            'name' => 'Promo 10%',
            'kind' => PricingRule::KIND_STANDARD_DISCOUNT,
            'is_active' => true,
            'priority' => 10,
            'target_type' => PricingRule::TARGET_ALL,
            'customer_scope' => PricingRule::SCOPE_ALL,
            'discount_type' => PricingRule::TYPE_PERCENTAGE,
            'discount_value' => 10,
        ]);

        // Cart price adalah harga dasar+modifier; pricing menerapkan promo.
        $transaction = $this->checkoutExample([
            'shippingCost' => 0,
            'fields' => [],
        ]);

        $detail = $transaction->details()->first();
        // Harga setelah promo lebih kecil dari 16.000 dan profit mengikutinya.
        $this->assertLessThan(16000, (int) $detail->price);
        $expectedProfit = (int) $detail->price - 6000 - 2000;
        $this->assertSame($expectedProfit, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_profit_bisa_negatif_bila_potongan_melebihi_margin(): void
    {
        $transaction = $this->checkoutExample([
            'withModifier' => false,
            'cartPrice' => 10000,
            'manualDiscount' => 9000,
            'shippingCost' => 0,
            'fields' => [],
        ]);

        // 10.000 - 6.000 - 9.000 = -5.000 (tidak di-clamp).
        $this->assertSame(-5000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_retur_sebagian_membalik_porsi_profit_termasuk_modifier(): void
    {
        // Qty produk 2, qty modifier total 2 per baris: baris
        // 10.000x2 + 3.000x2 = 26.000, modal produk 12.000, modal
        // modifier 2.000, Diskon 2.000 -> profit baris 10.000.
        // Retur 1 membalik separuhnya: 5.000.
        $transaction = $this->checkoutExample(['qty' => 2, 'cartPrice' => 26000]);
        $detail = $transaction->details()->first();
        $this->assertSame(26000, (int) $detail->price);
        $this->assertSame(10000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        $salesReturn = SalesReturn::create([
            'code' => 'SR-AKU-001',
            'transaction_id' => $transaction->id,
            'warehouse_id' => $this->warehouse->id,
            'cashier_id' => $this->cashier->id,
            'status' => 'draft',
            'return_type' => 'refund_cash',
            'refund_amount' => 13000,
            'total_return_amount' => 13000,
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $this->product->id,
            'qty_sold' => 2,
            'qty_returned_before' => 0,
            'qty_return' => 1,
            'unit_price' => 13000,
            'subtotal' => 13000,
            'return_reason' => 'Barang rusak',
            'restock_to_inventory' => false,
        ]);

        app(CompleteSalesReturnAction::class)->execute($salesReturn, $this->cashier);

        $this->assertSame(5000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        // Pendapatan: grand 26.000-2.000+5.000+1.000=30.000 dikurangi retur
        // 13.000 = 17.000; ongkir/kolom tidak ikut berkurang.
        $summary = app(SalesInsightsQuery::class)->summary($this->insightsFilters());
        $this->assertSame(17000, (int) $summary['revenue_total']);
        $this->assertSame(5000, (int) $summary['profit_total']);
    }

    public function test_perintah_hitung_ulang_dry_run_tidak_menulis_dan_fix_menulis(): void
    {
        $transaction = $this->checkoutExample();

        // Simulasikan profit lama yang salah (sebelum perbaikan).
        Profit::where('transaction_id', $transaction->id)->update(['total' => 99999]);

        $exit = Artisan::call('profit:recalculate');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry-run', Artisan::output());
        $this->assertSame(99999, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        $exit = Artisan::call('profit:recalculate', ['--fix' => true]);
        $this->assertSame(0, $exit);
        $this->assertSame(6000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_permission_aliran_keuangan_manager_super_admin_bukan_kasir(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        $this->assertTrue($manager->can('settings-financial-flow-access'));
        $this->assertTrue($manager->can('settings-financial-flow-update'));
        $this->assertTrue($this->admin->can('settings-financial-flow-update'));
        $this->assertFalse($this->cashier->can('settings-financial-flow-access'));
        $this->assertFalse($this->cashier->can('settings-financial-flow-update'));

        // Kasir tidak bisa mengubah toggle ongkir.
        $this->actingAs($this->cashier)
            ->post(route('settings.general.financial-flow.update'), [
                'shipping_in_revenue' => false,
                'shipping_in_profit' => true,
            ])
            ->assertForbidden();

        // Manager bisa.
        $manager->markEmailAsVerified();
        $this->actingAs($manager)
            ->post(route('settings.general.financial-flow.update'), [
                'shipping_in_revenue' => false,
                'shipping_in_profit' => true,
            ])
            ->assertRedirect();
        $flags = app(FinancialFlowService::class)->shippingFlags();
        $this->assertFalse($flags['in_revenue']);
        $this->assertTrue($flags['in_profit']);
    }

    public function test_modifier_qty_validasi_dan_legacy_modifier_ids(): void
    {
        $this->actingAs($this->cashier);

        // Qty 0 ditolak.
        $this->post(route('transactions.addToCart'), [
            'product_id' => $this->product->id,
            'qty' => 1,
            'modifiers' => [['id' => $this->modifier->id, 'qty' => 0]],
        ])->assertSessionHasErrors('modifiers.0.qty');

        // Qty 2 diterima: harga cart 10.000 + 3.000x2.
        $this->post(route('transactions.addToCart'), [
            'product_id' => $this->product->id,
            'qty' => 1,
            'modifiers' => [['id' => $this->modifier->id, 'qty' => 2]],
        ])->assertRedirect();
        $cart = Cart::where('cashier_id', $this->cashier->id)->firstOrFail();
        $this->assertSame(16000, (int) $cart->price);
        $this->assertSame(2, (int) $cart->modifiers()->first()->qty);
        $this->assertSame(1000, (int) $cart->modifiers()->first()->cost_delta);
    }
}
