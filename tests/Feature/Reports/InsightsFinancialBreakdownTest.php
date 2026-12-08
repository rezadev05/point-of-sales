<?php

namespace Tests\Feature\Reports;

use App\Enums\SalesReturnStatus;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Kartu Rincian Keuangan Insights: seluruh komponen keuangan
 * mengikuti filter yang sama dan rekonsiliasi ke grand total,
 * pendapatan bersih, dan profit summary Insights.
 */
class InsightsFinancialBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Customer $customer;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

        $outlet = Outlet::create([
            'code' => 'FIN',
            'name' => 'Financial Outlet',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);
        $this->warehouse = Warehouse::create([
            'outlet_id' => $outlet->id,
            'code' => 'FIN-WH',
            'name' => 'Financial Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $this->customer = Customer::create([
            'name' => 'Financial Customer',
            'no_telp' => '628185555558',
            'address' => 'Jl. Rincian Keuangan',
        ]);
        $this->category = Category::create([
            'name' => 'Financial Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
    }

    /**
     * Transaksi contoh: subtotal dasar 20.000, promo 2.000,
     * diskon manual 1.000, voucher 500, poin 500, kolom Diskon
     * Tambahan 1.000, ongkir 5.000, PPN exclusive 1.650,
     * PPN inclusive (keterangan) 1.100, kolom Biaya Layanan 1.000.
     * Grand: 18.000-1.000-500-500-1.000+5.000+1.650+1.000 = 22.650.
     */
    private function createExampleTransaction(User $cashier, string $createdAt): Transaction
    {
        $transaction = Transaction::create([
            'cashier_id' => $cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $this->customer->id,
            'invoice' => 'FIN-'.strtoupper((string) str()->random(6)),
            'cash' => 22650,
            'change' => 0,
            'discount' => 1000,
            'customer_voucher_discount' => 500,
            'loyalty_discount_total' => 500,
            'custom_reducing_total' => 1000,
            'custom_additive_total' => 1000,
            'shipping_cost' => 5000,
            'shipping_in_revenue' => true,
            'shipping_in_profit' => false,
            'tax_rate' => 11,
            'tax_total' => 2750,
            'tax_exclusive_total' => 1650,
            'tax_inclusive_total' => 1100,
            'grand_total' => 22650,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $transaction->forceFill([
            'created_at' => Carbon::parse($createdAt),
            'updated_at' => Carbon::parse($createdAt),
        ])->saveQuietly();

        $product = Product::create([
            'image' => 'product.png',
            'barcode' => 'FIN-'.strtoupper((string) str()->random(6)),
            'sku' => 'FIN-'.strtoupper((string) str()->random(6)),
            'title' => 'Produk Rincian',
            'description' => 'Produk Rincian',
            'buy_price' => 6000,
            'sell_price' => 20000,
            'category_id' => $this->category->id,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
        $detail = $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => 2,
            'base_unit_price' => 10000,
            'unit_price' => 9000,
            'price' => 18000,
            'discount_total' => 2000,
            'unit_cost' => 6000,
        ]);
        $transaction->adjustments()->createMany([
            [
                'field_name' => 'Diskon Tambahan',
                'field_type' => 'subtract',
                'value_mode' => 'nominal',
                'input_value' => 1000,
                'amount' => 1000,
                'sort_order' => 1,
                'masuk_pendapatan' => true,
                'masuk_profit' => true,
            ],
            [
                'field_name' => 'Biaya Layanan',
                'field_type' => 'add',
                'value_mode' => 'nominal',
                'input_value' => 1000,
                'amount' => 1000,
                'sort_order' => 2,
                'masuk_pendapatan' => true,
                'masuk_profit' => false,
            ],
        ]);
        Profit::create([
            'transaction_id' => $transaction->id,
            'transaction_detail_id' => $detail->id,
            'kind' => 'line',
            'total' => 4000,
        ]);

        return $transaction;
    }

    public function test_rincian_keuangan_rekonsiliasi_dan_mengikuti_filter(): void
    {
        $cashierA = User::factory()->create(['name' => 'Kasir A']);
        $cashierB = User::factory()->create(['name' => 'Kasir B']);

        $example = $this->createExampleTransaction($cashierA, '2026-05-01 08:00:00');

        // Retur selesai 9.000 (1 dari 2 item) mengurangi pendapatan.
        $detail = $example->details()->first();
        $salesReturn = SalesReturn::create([
            'code' => 'SR-FIN-001',
            'transaction_id' => $example->id,
            'customer_id' => $this->customer->id,
            'status' => SalesReturnStatus::Completed,
            'return_type' => 'refund_cash',
            'refund_amount' => 9000,
            'total_return_amount' => 9000,
            'completed_at' => Carbon::parse('2026-05-03 10:00:00'),
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => 2,
            'qty_return' => 1,
            'unit_price' => 9000,
            'subtotal' => 9000,
            'return_reason' => 'Barang rusak',
            'restock_to_inventory' => true,
        ]);

        // Transaksi kasir B di tanggal lain tidak ikut filter kasir A.
        $this->createExampleTransaction($cashierB, '2026-05-02 09:00:00');

        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', [
                'start_date' => '2026-05-01',
                'end_date' => '2026-05-01',
                'cashier_id' => $cashierA->id,
            ]))
            ->assertInertia(function (Assert $page) {
                $props = $page->toArray()['props'];
                $b = $props['financialBreakdown'];

                $this->assertSame(1, $b['transactions_count']);
                $this->assertSame(20000, $b['product_subtotal']);
                $this->assertSame(2000, $b['promo_discount_total']);
                $this->assertSame(18000, $b['subtotal_after_promo']);
                $this->assertSame(1000, $b['manual_discount_total']);
                $this->assertSame(500, $b['voucher_discount_total']);
                $this->assertSame(500, $b['loyalty_discount_total']);
                $this->assertSame(
                    [['name' => 'Diskon Tambahan', 'amount' => 1000]],
                    $b['custom_reducing']
                );
                $this->assertSame(5000, $b['shipping_cost']);
                $this->assertSame(1650, $b['tax_exclusive_total']);
                $this->assertSame(1100, $b['tax_inclusive_total']);
                $this->assertSame(
                    [['name' => 'Biaya Layanan', 'amount' => 1000]],
                    $b['custom_additive']
                );
                $this->assertSame(22650, $b['grand_total']);
                $this->assertSame(9000, $b['completed_returns_total']);
                $this->assertSame(13650, $b['net_revenue_total']);
                $this->assertSame(4000, $b['profit_total']);

                // Rekonsiliasi komponen ke grand total.
                $this->assertSame(
                    $b['grand_total'],
                    $b['subtotal_after_promo']
                        - $b['manual_discount_total']
                        - $b['voucher_discount_total']
                        - $b['loyalty_discount_total']
                        - $b['custom_reducing_total']
                        + $b['shipping_cost']
                        + $b['tax_exclusive_total']
                        + $b['custom_additive_total']
                );
                // Cocok dengan summary Insights filter yang sama.
                $this->assertSame($props['summary']['revenue_total'], $b['net_revenue_total']);
                $this->assertSame($props['summary']['profit_total'], $b['profit_total']);
            });
    }

    public function test_permission_rincian_keuangan_manager_super_admin_bukan_kasir(): void
    {
        $this->assertTrue(
            Permission::where('name', 'insights-financial-breakdown-access')->exists()
        );

        $manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();

        $this->assertTrue($manager->can('insights-financial-breakdown-access'));
        $this->assertTrue($this->admin->can('insights-financial-breakdown-access'));
        $this->assertFalse($cashier->can('insights-financial-breakdown-access'));

        $reportsOnly = User::factory()->create();
        $reportsOnly->givePermissionTo('reports-access');
        $reportsOnly->markEmailAsVerified();
        $this->actingAs($reportsOnly)
            ->get(route('reports.insights.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('financialBreakdown', null));

        $manager->markEmailAsVerified();
        $this->actingAs($manager)
            ->get(route('reports.insights.index'))
            ->assertInertia(function (Assert $page) {
                $this->assertNotNull($page->toArray()['props']['financialBreakdown']);
            });
    }
}
