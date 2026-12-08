<?php

namespace Tests\Feature\Transactions;

use App\Actions\SalesReturn\CompleteSalesReturnAction;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Reports\SalesInsightsQuery;
use App\Queries\Reports\SalesReportQuery;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * PPN exclusive ditambah ke grand total; PPN inclusive sudah
 * termasuk harga produk, tidak ditagih dua kali, dan profitnya
 * dihitung dari nilai bersih tanpa PPN.
 */
class PpnInclusiveTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $warehouse;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->category = Category::create(['name' => 'Kategori PPN']);
        app(CashierShiftService::class)->openShift(
            $this->cashier, $this->cashier, 0, null, $this->warehouse->id
        );
    }

    private function product(int $sellPrice, string $taxType): Product
    {
        static $seq = 0;
        $seq++;
        $product = Product::create([
            'title' => 'Produk PPN '.$seq,
            'sku' => 'SKU-PPN-'.$seq,
            'buy_price' => 6000,
            'sell_price' => $sellPrice,
            'stock' => 100,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-PPN-'.$seq,
            'description' => 'test',
            'tax_type' => $taxType,
            'tax_rate' => 11,
            'category_id' => $this->category->id,
        ]);
        $this->warehouse->products()->attach($product->id, ['stock' => 100]);

        return $product;
    }

    /** @param array<int, array{0: Product, 1: int}> $lines */
    private function checkout(array $lines, int $shippingCost = 0): Transaction
    {
        foreach ($lines as [$product, $qty]) {
            Cart::create([
                'cashier_id' => $this->cashier->id,
                'warehouse_id' => $this->warehouse->id,
                'product_id' => $product->id,
                'conversion_factor' => 1,
                'qty' => $qty,
                'price' => $product->sell_price * $qty,
            ]);
        }

        return app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id,
            customer: null,
            voucher: null,
            manualDiscount: 0,
            shippingCost: $shippingCost,
            requestedRedeemPoints: 0,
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
            fields: [],
        ))->transaction;
    }

    public function test_inclusive_tidak_ditagih_dua_kali_dan_profit_dari_nilai_bersih(): void
    {
        $transaction = $this->checkout([[$this->product(11100, 'inclusive'), 1]]);

        $this->assertSame(11100, (int) $transaction->grand_total);
        $this->assertSame(1100, (int) $transaction->tax_total);
        $this->assertSame(0, (int) $transaction->tax_exclusive_total);
        $this->assertSame(1100, (int) $transaction->tax_inclusive_total);
        // Profit: (11.100 - 1.100) - 6.000 = 4.000.
        $this->assertSame(4000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        $detail = $transaction->details()->first();
        $this->assertSame('inclusive', $detail->tax_type);
        $this->assertSame(1100, (int) $detail->tax_amount);

        // Margin per produk SQL + sheet Produk konsisten.
        $filters = ['warehouse_ids' => collect([$this->warehouse->id]), 'include_legacy' => true];
        $margin = app(SalesInsightsQuery::class)->marginByProduct($filters);
        $this->assertSame(4000, (int) collect($margin)->sum('profit_total'));
        $productRows = app(SalesReportQuery::class)
            ->exportData([], collect([$this->warehouse->id]))['productRows'];
        $this->assertSame(4000, (int) collect($productRows)->sum(fn ($row) => $row->profit));
    }

    public function test_exclusive_ditambah_ke_grand_total_profit_tetap(): void
    {
        $transaction = $this->checkout([[$this->product(10000, 'exclusive'), 1]]);

        $this->assertSame(11100, (int) $transaction->grand_total);
        $this->assertSame(1100, (int) $transaction->tax_exclusive_total);
        $this->assertSame(0, (int) $transaction->tax_inclusive_total);
        $this->assertSame(4000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_campuran_exclusive_inclusive_dan_ongkir_kena_pajak(): void
    {
        // Inclusive 11.100 (PPN termasuk 1.100) + exclusive 10.000
        // (PPN ditambah 1.100) + ongkir 5.000 (pajak ongkir 550).
        // Grand: 21.100 + 5.000 + 1.100 + 550 = 27.750.
        $transaction = $this->checkout([
            [$this->product(11100, 'inclusive'), 1],
            [$this->product(10000, 'exclusive'), 1],
        ], shippingCost: 5000);

        $this->assertSame(27750, (int) $transaction->grand_total);
        $this->assertSame(1650, (int) $transaction->tax_exclusive_total);
        $this->assertSame(1100, (int) $transaction->tax_inclusive_total);
        $this->assertSame(2750, (int) $transaction->tax_total);
        // Profit dua baris: 4.000 + 4.000 (ongkir tidak masuk profit).
        $this->assertSame(8000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_retur_produk_inclusive_membalik_profit_dan_pendapatan(): void
    {
        $product = $this->product(11100, 'inclusive');
        $transaction = $this->checkout([[$product, 2]]);
        $detail = $transaction->details()->first();
        $this->assertSame(22200, (int) $transaction->grand_total);
        $this->assertSame(8000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        $salesReturn = SalesReturn::create([
            'code' => 'SR-PPN-001',
            'transaction_id' => $transaction->id,
            'warehouse_id' => $this->warehouse->id,
            'cashier_id' => $this->cashier->id,
            'status' => 'draft',
            'return_type' => 'refund_cash',
            'refund_amount' => 11100,
            'total_return_amount' => 11100,
        ]);
        $salesReturn->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $product->id,
            'qty_sold' => 2,
            'qty_returned_before' => 0,
            'qty_return' => 1,
            'unit_price' => 11100,
            'subtotal' => 11100,
            'return_reason' => 'Barang rusak',
            'restock_to_inventory' => false,
        ]);

        app(CompleteSalesReturnAction::class)->execute($salesReturn, $this->cashier);

        $this->assertSame(4000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
        $summary = app(SalesInsightsQuery::class)->summary([
            'warehouse_ids' => collect([$this->warehouse->id]),
            'include_legacy' => true,
        ]);
        $this->assertSame(11100, (int) $summary['revenue_total']);
        $this->assertSame(4000, (int) $summary['profit_total']);
    }

    public function test_hitung_ulang_memperbaiki_profit_inclusive_lama_tanpa_snapshot(): void
    {
        $transaction = $this->checkout([[$this->product(11100, 'inclusive'), 1]]);

        // Simulasikan data lama: snapshot pajak detail kosong dan
        // profit tercatat dari harga termasuk pajak (5.100).
        $transaction->details()->update([
            'tax_type' => null,
            'tax_rate' => null,
            'tax_amount' => 0,
        ]);
        Profit::where('transaction_id', $transaction->id)->update(['total' => 5100]);

        $this->assertSame(0, Artisan::call('profit:recalculate'));
        $this->assertSame(5100, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));

        $this->assertSame(0, Artisan::call('profit:recalculate', ['--fix' => true]));
        $this->assertSame(4000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }
}
