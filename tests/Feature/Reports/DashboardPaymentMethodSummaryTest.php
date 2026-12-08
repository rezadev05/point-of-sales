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
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DashboardPaymentMethodSummaryTest extends TestCase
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
            'code' => 'PAY',
            'name' => 'Payment Outlet',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'outlet_id' => $outlet->id,
            'code' => 'PAY-WH',
            'name' => 'Payment Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->customer = Customer::create([
            'name' => 'Payment Customer',
            'no_telp' => '628185555555',
            'address' => 'Jl. Metode Bayar',
        ]);

        $this->category = Category::create([
            'name' => 'Payment Category',
            'description' => 'Testing',
            'image' => 'category.png',
        ]);
    }

    public function test_payment_method_summary_counts_all_methods_split_and_percentages(): void
    {
        // Non-tender terbayar per metode.
        $this->createTransaction('cash', 'paid', 100_000);
        $this->createTransaction('bank_transfer', 'paid', 45_000);
        $this->createTransaction('qris', 'paid', 30_000);
        $this->createTransaction('xendit', 'paid', 20_000);
        $this->createTransaction('midtrans', 'paid', 10_000);

        // Tender tunggal: hanya dihitung sekali lewat tender-nya.
        $single = $this->createTransaction('bank_transfer', 'paid', 5_000);
        $this->createTender($single, 'bank_transfer', 5_000);

        // Split: tunai 15.000 (diterima 20.000, kembali 5.000) + QRIS 25.000.
        // Yang dihitung tender.amount, bukan cash_received.
        $split = $this->createTransaction('split', 'paid', 40_000);
        $this->createTender($split, 'cash', 15_000, cashReceived: 20_000, change: 5_000);
        $this->createTender($split, 'qris', 25_000);

        // Belum masuk: pending, piutang, dan tender pending tidak dihitung.
        $this->createTransaction('midtrans', 'pending', 999_000);
        $this->createTransaction('pay_later', 'unpaid', 888_000);
        $pendingSplit = $this->createTransaction('split', 'pending', 777_000);
        $this->createTender($pendingSplit, 'xendit', 777_000, status: 'pending');

        $response = $this->actingAs($this->admin)->get(route('dashboard'));

        $response->assertInertia(function (Assert $page) {
            $summary = $page->toArray()['props']['paymentMethodSummary'];

            $this->assertSame(
                ['cash', 'bank_transfer', 'qris', 'xendit', 'midtrans'],
                array_column($summary, 'method')
            );
            $this->assertSame(
                ['Tunai', 'Transfer Bank', 'QRIS', 'Xendit', 'Midtrans'],
                array_column($summary, 'label')
            );
            // Total kelima metode: 250.000.
            $this->assertSame(
                [115_000, 50_000, 55_000, 20_000, 10_000],
                array_column($summary, 'total')
            );
            $this->assertSame(
                [46.0, 20.0, 22.0, 8.0, 4.0],
                array_map(fn ($row) => (float) $row['percentage'], $summary)
            );
        });
    }

    public function test_completed_return_reduces_original_method_and_draft_is_ignored(): void
    {
        $product = $this->createProduct();

        // Tunai 40.000 (2 item), 1 item diretur selesai -> neto 20.000.
        $cash = $this->createTransaction('cash', 'paid', 40_000);
        $cashDetail = $this->createDetail($cash, $product, 2, 40_000);
        $this->createSalesReturn($cash, $cashDetail, 1, SalesReturnStatus::Completed);

        // Split tunai 10.000 + QRIS 30.000, retur selesai 20.000
        // dialokasikan proporsional: tunai -5.000, QRIS -15.000.
        $split = $this->createTransaction('split', 'paid', 40_000);
        $this->createTender($split, 'cash', 10_000);
        $this->createTender($split, 'qris', 30_000);
        $splitDetail = $this->createDetail($split, $product, 2, 40_000);
        $this->createSalesReturn($split, $splitDetail, 1, SalesReturnStatus::Completed);

        // QRIS 10.000 dengan retur draft: tidak mengurangi.
        $qris = $this->createTransaction('qris', 'paid', 10_000);
        $qrisDetail = $this->createDetail($qris, $product, 1, 10_000);
        $this->createSalesReturn($qris, $qrisDetail, 1, SalesReturnStatus::Draft);

        $response = $this->actingAs($this->admin)->get(route('dashboard'));

        $response->assertInertia(function (Assert $page) {
            $summary = collect($page->toArray()['props']['paymentMethodSummary'])
                ->keyBy('method');

            // Tunai: 40.000 + 10.000 - 20.000 - 5.000 = 25.000.
            $this->assertSame(25_000, $summary['cash']['total']);
            // QRIS: 30.000 - 15.000 + 10.000 = 25.000.
            $this->assertSame(25_000, $summary['qris']['total']);
            $this->assertSame(0, $summary['bank_transfer']['total']);
            $this->assertSame(50.0, (float) $summary['cash']['percentage']);
            $this->assertSame(50.0, (float) $summary['qris']['percentage']);
        });
    }

    public function test_permission_is_seeded_for_manager_and_super_admin_but_not_cashier(): void
    {
        $this->assertTrue(
            Permission::where('name', 'dashboard-payment-methods-access')->exists()
        );

        $manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();

        $this->assertTrue($manager->can('dashboard-payment-methods-access'));
        $this->assertTrue($this->admin->can('dashboard-payment-methods-access'));
        $this->assertFalse($cashier->can('dashboard-payment-methods-access'));

        // Kasir tidak menerima data ringkasannya sama sekali.
        $cashier->markEmailAsVerified();
        $this->actingAs($cashier)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('paymentMethodSummary', null));

        $manager->markEmailAsVerified();
        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertInertia(function (Assert $page) {
                $summary = $page->toArray()['props']['paymentMethodSummary'];
                $this->assertCount(5, $summary);
            });
    }

    private function createTransaction(string $method, string $status, int $grandTotal): Transaction
    {
        static $seq = 0;
        $seq++;

        return Transaction::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $this->customer->id,
            'invoice' => 'PAY-'.$seq.'-'.strtoupper((string) str()->random(6)),
            'cash' => $method === 'cash' ? $grandTotal : 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => $grandTotal,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function createTender(
        Transaction $transaction,
        string $method,
        int $amount,
        int $cashReceived = 0,
        int $change = 0,
        string $status = 'paid',
    ): TransactionTender {
        return TransactionTender::create([
            'transaction_id' => $transaction->id,
            'method' => $method,
            'amount' => $amount,
            'cash_received' => $cashReceived ?: $amount,
            'change' => $change,
            'payment_status' => $status,
        ]);
    }

    private function createProduct(): Product
    {
        return Product::create([
            'image' => 'product.png',
            'barcode' => 'PAY-PROD-1',
            'sku' => 'PAY-PROD-1',
            'title' => 'Payment Product',
            'description' => 'Payment Product',
            'buy_price' => 5_000,
            'sell_price' => 20_000,
            'category_id' => $this->category->id,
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

    private function createSalesReturn(Transaction $transaction, $detail, int $qtyReturn, SalesReturnStatus $status): void
    {
        static $seq = 0;
        $seq++;
        $unitPrice = (int) round($detail->price / max(1, (int) $detail->qty));

        $salesReturn = SalesReturn::create([
            'code' => 'SR-PAY-'.$seq.'-'.strtoupper((string) str()->random(4)),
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
