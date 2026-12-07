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
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardRevenueTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Outlet $outlet;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->user = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->user->markEmailAsVerified();

        $this->outlet = Outlet::create([
            'code' => 'DSH',
            'name' => 'Dashboard Outlet',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id,
            'code' => 'DSH-WH',
            'name' => 'Dashboard Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    public function test_completed_sales_return_is_excluded_from_dashboard_revenue(): void
    {
        $category = Category::create([
            'name' => 'Dashboard Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
        $customer = Customer::create([
            'name' => 'Dashboard Customer',
            'no_telp' => '628183333333',
            'address' => 'Jl. Dashboard Retur',
        ]);
        $cashier = User::factory()->create(['name' => 'Cashier Dashboard']);
        $product = $this->createProduct($category, 'Return Product', 'RET-001', 10_000, 20_000);

        $transaction = $this->createTransaction($cashier, $customer, Carbon::now(), $product, 2);

        $detail = $transaction->refresh()->details->first();
        $this->createSalesReturn($transaction, $detail, 1, SalesReturnStatus::Completed);
        // CompleteSalesReturnAction membalik margin retur lewat tabel profits:
        // (harga satuan 20.000 - harga beli 10.000) x 1 = 10.000.
        $transaction->profits()->create(['total' => -10_000]);

        $response = $this->actingAs($this->user)->get(route('dashboard'));

        $response->assertInertia(function (Assert $page) {
            $props = $page->toArray()['props'];

            // Pendapatan neto: 40.000 - 20.000 (1 item diretur).
            $this->assertSame(20_000, $props['totalRevenue']);
            $this->assertSame(20_000, $props['todaySales']);
            $this->assertSame(20_000, $props['currentMonthSales']);
            $this->assertSame(20_000, $props['averageOrder']);
            $this->assertSame(1, $props['totalTransactions']);
            // Keuntungan tetap dari tabel profits: 20.000 - 10.000.
            $this->assertSame(10_000, $props['totalProfit']);
            $this->assertSame(10_000, $props['todayProfit']);

            $this->assertCount(1, $props['revenueTrend']);
            $this->assertSame(20_000, $props['revenueTrend'][0]['total']);

            $this->assertSame(20_000, $props['topCustomers'][0]['total']);
            $this->assertSame(1, $props['topCustomers'][0]['orders']);

            $this->assertSame(20_000, $props['topProducts'][0]['total']);
            $this->assertSame(1, $props['topProducts'][0]['qty']);

            // Total per baris transaksi terakhir tidak berubah.
            $this->assertSame(40_000, $props['recentTransactions'][0]['total']);
        });
    }

    public function test_draft_sales_return_does_not_change_dashboard_revenue(): void
    {
        $category = Category::create([
            'name' => 'Dashboard Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
        $customer = Customer::create([
            'name' => 'Dashboard Customer',
            'no_telp' => '628184444444',
            'address' => 'Jl. Dashboard Draft',
        ]);
        $cashier = User::factory()->create(['name' => 'Cashier Draft']);
        $product = $this->createProduct($category, 'Draft Return Product', 'DRF-001', 10_000, 20_000);

        $transaction = $this->createTransaction($cashier, $customer, Carbon::now(), $product, 2);

        $detail = $transaction->refresh()->details->first();
        $this->createSalesReturn($transaction, $detail, 1, SalesReturnStatus::Draft);

        $response = $this->actingAs($this->user)->get(route('dashboard'));

        $response->assertInertia(function (Assert $page) {
            $props = $page->toArray()['props'];

            $this->assertSame(40_000, $props['totalRevenue']);
            $this->assertSame(40_000, $props['todaySales']);
            $this->assertSame(20_000, $props['totalProfit']);
            $this->assertSame(40_000, $props['topCustomers'][0]['total']);
            $this->assertSame(40_000, $props['topProducts'][0]['total']);
            $this->assertSame(2, $props['topProducts'][0]['qty']);
        });
    }

    private function createProduct(Category $category, string $title, string $sku, int $buyPrice, int $sellPrice): Product
    {
        return Product::create([
            'image' => 'product.png',
            'barcode' => $sku,
            'sku' => $sku,
            'title' => $title,
            'description' => $title,
            'buy_price' => $buyPrice,
            'sell_price' => $sellPrice,
            'category_id' => $category->id,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
    }

    private function createTransaction(User $cashier, Customer $customer, Carbon $createdAt, Product $product, int $qty): Transaction
    {
        $lineTotal = $product->sell_price * $qty;

        $transaction = Transaction::create([
            'cashier_id' => $cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-'.strtoupper((string) str()->random(8)),
            'cash' => $lineTotal,
            'change' => 0,
            'discount' => 0,
            'grand_total' => $lineTotal,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        $transaction->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->saveQuietly();

        $detail = $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => $qty,
            'base_unit_price' => $product->sell_price,
            'unit_price' => $product->sell_price,
            'price' => $lineTotal,
        ]);
        $detail->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->saveQuietly();

        $profit = $transaction->profits()->create([
            'total' => $lineTotal - ($product->buy_price * $qty),
        ]);
        $profit->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->saveQuietly();

        return $transaction;
    }

    private function createSalesReturn(Transaction $transaction, $detail, int $qtyReturn, SalesReturnStatus $status): void
    {
        static $seq = 0;
        $seq++;
        $unitPrice = (int) round($detail->price / max(1, (int) $detail->qty));

        $salesReturn = SalesReturn::create([
            'code' => 'SR-TEST-'.$seq.'-'.strtoupper((string) str()->random(4)),
            'transaction_id' => $transaction->id,
            'customer_id' => $transaction->customer_id,
            'status' => $status,
            'return_type' => 'refund_cash',
            'refund_amount' => $qtyReturn * $unitPrice,
            'total_return_amount' => $qtyReturn * $unitPrice,
            'completed_at' => $status === SalesReturnStatus::Completed ? now() : null,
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
