<?php

namespace Tests\Feature\Reports;

use App\Enums\SalesReturnStatus;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionTender;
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

class InsightsPaymentMethodSummaryTest extends TestCase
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
            'code' => 'INS',
            'name' => 'Insights Outlet',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'outlet_id' => $outlet->id,
            'code' => 'INS-WH',
            'name' => 'Insights Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->customer = Customer::create([
            'name' => 'Insights Customer',
            'no_telp' => '628185555556',
            'address' => 'Jl. Insights Metode Bayar',
        ]);

        $this->category = Category::create([
            'name' => 'Insights Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
    }

    public function test_payment_method_summary_follows_date_cashier_and_customer_filters(): void
    {
        $cashierA = User::factory()->create(['name' => 'Cashier A']);
        $cashierB = User::factory()->create(['name' => 'Cashier B']);
        $otherCustomer = Customer::create([
            'name' => 'Other Customer',
            'no_telp' => '628185555557',
            'address' => 'Jl. Lain',
        ]);

        $this->createTransaction('cash', 100_000, $cashierA, '2026-05-01 08:00:00');
        $this->createTransaction('qris', 30_000, $cashierB, '2026-05-02 09:00:00');

        // Split kasir B untuk pelanggan lain: tender ikut filter transaksi asalnya.
        $split = $this->createTransaction('split', 20_000, $cashierB, '2026-05-02 10:00:00', $otherCustomer);
        $this->createTender($split, 'cash', 10_000);
        $this->createTender($split, 'qris', 10_000);

        // Tanpa filter: semua dana terbayar.
        $this->actingAs($this->admin)
            ->get(route('reports.insights.index'))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(110_000, $summary['cash']['total']);
                $this->assertSame(40_000, $summary['qris']['total']);
            });

        // Filter tanggal + kasir: hanya transaksi kasir B pada 2026-05-02.
        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', [
                'start_date' => '2026-05-02',
                'end_date' => '2026-05-02',
                'cashier_id' => $cashierB->id,
            ]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(10_000, $summary['cash']['total']);
                $this->assertSame(40_000, $summary['qris']['total']);
                $this->assertSame(20.0, (float) $summary['cash']['percentage']);
                $this->assertSame(80.0, (float) $summary['qris']['percentage']);
            });

        // Filter pelanggan: hanya split pelanggan lain.
        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', ['customer_id' => $otherCustomer->id]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(10_000, $summary['cash']['total']);
                $this->assertSame(10_000, $summary['qris']['total']);
            });
    }

    public function test_payment_method_summary_follows_category_filter(): void
    {
        $otherCategory = Category::create([
            'name' => 'Other Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
        $productA = $this->createProduct($this->category, 'INS-CAT-A');
        $productB = $this->createProduct($otherCategory, 'INS-CAT-B');

        $cash = $this->createTransaction('cash', 40_000, $this->admin, '2026-05-01 08:00:00');
        $this->createDetail($cash, $productA, 2, 40_000);

        $qris = $this->createTransaction('qris', 30_000, $this->admin, '2026-05-01 09:00:00');
        $this->createDetail($qris, $productB, 1, 30_000);

        // Split berisi produk kategori lain: tender-nya ikut tersaring.
        $split = $this->createTransaction('split', 20_000, $this->admin, '2026-05-01 10:00:00');
        $this->createTender($split, 'cash', 10_000);
        $this->createTender($split, 'qris', 10_000);
        $this->createDetail($split, $productB, 1, 20_000);

        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', ['category_id' => $this->category->id]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(40_000, $summary['cash']['total']);
                $this->assertSame(0, $summary['qris']['total']);
            });

        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', ['category_id' => $otherCategory->id]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(10_000, $summary['cash']['total']);
                $this->assertSame(40_000, $summary['qris']['total']);
            });
    }

    public function test_completed_return_nets_against_filtered_original_transaction(): void
    {
        $product = $this->createProduct($this->category, 'INS-RET-1');

        // Transaksi tunai 40.000 pada Mei, retur selesai 20.000 baru
        // diselesaikan Juni: tetap mengurangi transaksi asalnya saat
        // filter Mei aktif (sama seperti pendapatan neto Insights).
        $cash = $this->createTransaction('cash', 40_000, $this->admin, '2026-05-01 08:00:00');
        $detail = $this->createDetail($cash, $product, 2, 40_000);
        $this->createSalesReturn($cash, $detail, 1, '2026-06-15 10:00:00');

        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', [
                'start_date' => '2026-05-01',
                'end_date' => '2026-05-31',
            ]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(20_000, $summary['cash']['total']);
            });

        // Filter Juni: transaksi asal di luar filter, retur tidak
        // dihitung sebagai pengurang tersendiri.
        $this->actingAs($this->admin)
            ->get(route('reports.insights.index', [
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-30',
            ]))
            ->assertInertia(function (Assert $page) {
                $summary = collect($page->toArray()['props']['paymentMethodSummary'])->keyBy('method');
                $this->assertSame(0, $summary['cash']['total']);
            });
    }

    public function test_permission_is_seeded_for_manager_and_super_admin_but_not_cashier(): void
    {
        $this->assertTrue(
            Permission::where('name', 'insights-payment-methods-access')->exists()
        );

        $manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();

        $this->assertTrue($manager->can('insights-payment-methods-access'));
        $this->assertTrue($this->admin->can('insights-payment-methods-access'));
        $this->assertFalse($cashier->can('insights-payment-methods-access'));

        // User dengan reports-access saja tidak menerima datanya.
        $reportsOnly = User::factory()->create();
        $reportsOnly->givePermissionTo('reports-access');
        $reportsOnly->markEmailAsVerified();
        $this->actingAs($reportsOnly)
            ->get(route('reports.insights.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('paymentMethodSummary', null));

        $manager->markEmailAsVerified();
        $this->actingAs($manager)
            ->get(route('reports.insights.index'))
            ->assertInertia(function (Assert $page) {
                $summary = $page->toArray()['props']['paymentMethodSummary'];
                $this->assertCount(5, $summary);
            });
    }

    private function createTransaction(
        string $method,
        int $grandTotal,
        User $cashier,
        string $createdAt,
        ?Customer $customer = null,
    ): Transaction {
        static $seq = 0;
        $seq++;

        $transaction = Transaction::create([
            'cashier_id' => $cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'invoice' => 'INS-PAY-'.$seq.'-'.strtoupper((string) str()->random(6)),
            'cash' => $method === 'cash' ? $grandTotal : 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => $grandTotal,
            'payment_method' => $method,
            'payment_status' => 'paid',
        ]);

        $transaction->forceFill([
            'created_at' => Carbon::parse($createdAt),
            'updated_at' => Carbon::parse($createdAt),
        ])->saveQuietly();

        return $transaction;
    }

    private function createTender(Transaction $transaction, string $method, int $amount): TransactionTender
    {
        return TransactionTender::create([
            'transaction_id' => $transaction->id,
            'method' => $method,
            'amount' => $amount,
            'cash_received' => $amount,
            'change' => 0,
            'payment_status' => 'paid',
        ]);
    }

    private function createProduct(Category $category, string $sku): Product
    {
        return Product::create([
            'image' => 'product.png',
            'barcode' => $sku,
            'sku' => $sku,
            'title' => 'Product '.$sku,
            'description' => 'Product '.$sku,
            'buy_price' => 5_000,
            'sell_price' => 20_000,
            'category_id' => $category->id,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
    }

    private function createDetail(Transaction $transaction, Product $product, int $qty, int $lineTotal)
    {
        return $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => $qty,
            'base_unit_price' => (int) round($lineTotal / $qty),
            'unit_price' => (int) round($lineTotal / $qty),
            'price' => $lineTotal,
        ]);
    }

    private function createSalesReturn(Transaction $transaction, $detail, int $qtyReturn, string $completedAt): void
    {
        static $seq = 0;
        $seq++;
        $unitPrice = (int) round($detail->price / max(1, (int) $detail->qty));

        $salesReturn = SalesReturn::create([
            'code' => 'SR-INS-'.$seq.'-'.strtoupper((string) str()->random(4)),
            'transaction_id' => $transaction->id,
            'customer_id' => $transaction->customer_id,
            'status' => SalesReturnStatus::Completed,
            'return_type' => 'refund_cash',
            'refund_amount' => $qtyReturn * $unitPrice,
            'total_return_amount' => $qtyReturn * $unitPrice,
            'completed_at' => Carbon::parse($completedAt),
        ]);

        SalesReturnItem::create([
            'sales_return_id' => $salesReturn->id,
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => (int) $detail->qty,
            'qty_return' => $qtyReturn,
            'unit_price' => $unitPrice,
            'subtotal' => $qtyReturn * $unitPrice,
            'return_reason' => 'Barang rusak',
            'restock_to_inventory' => true,
        ]);
    }
}
