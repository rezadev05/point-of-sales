<?php

namespace Tests\Feature\Reports;

use App\Enums\SalesReturnStatus;
use App\Exports\SalesReportExport;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Reports\SalesReportQuery;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class SalesReportExportTest extends TestCase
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
            'code' => 'RPT',
            'name' => 'Report Outlet',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'outlet_id' => $this->outlet->id,
            'code' => 'RPT-WH',
            'name' => 'Report Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    public function test_sales_report_export_downloads_xlsx_with_summary_and_detail_sheets(): void
    {
        $category = Category::create(['name' => 'Kategori Export', 'description' => 'Testing', 'image' => 'category.png']);
        $customer = Customer::create(['name' => 'Pelanggan Export', 'no_telp' => '628180000001', 'address' => 'Jl. Export 1']);
        $cashier = User::factory()->create(['name' => 'Kasir Export']);
        $product = $this->createProduct($category, 'Produk Export', 'EXP-001', 10_000, 20_000);

        $first = $this->createTransaction($cashier, $customer, Carbon::parse('2026-05-01 08:00:00'), $product, 2);
        $second = $this->createTransaction($cashier, $customer, Carbon::parse('2026-05-02 14:30:00'), $product, 1);

        $response = $this->actingAs($this->user)->get(route('reports.sales.export'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('laporan-penjualan-semua-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));

        $spreadsheet = $this->parseExport();

        $this->assertSame(['Ringkasan', 'Detail', 'Produk'], $spreadsheet->getSheetNames());

        $summaryRows = $spreadsheet->getSheetByName('Ringkasan')->toArray();
        $summary = [];
        foreach ($summaryRows as $row) {
            if (is_string($row[0] ?? null) && $row[0] !== '' && isset($row[1])) {
                $summary[$row[0]] = $row[1];
            }
        }
        $this->assertEquals(2, $summary['Jumlah Transaksi']);
        $this->assertEquals(60_000, $summary['Pendapatan Bersih']);
        $this->assertEquals(30_000, $summary['Total Profit']);
        $this->assertEquals(3, $summary['Item Terjual']);
        $this->assertEquals(0, $summary['Diskon Diberikan']);
        $this->assertEquals(30_000, $summary['Rata-rata Order']);
        $this->assertSame('Semua periode', $summary['Periode']);

        $detail = $spreadsheet->getSheetByName('Detail')->toArray();
        $this->assertSame(
            ['No', 'Invoice', 'Tanggal', 'Pelanggan', 'Kasir', 'Item', 'Total', 'Retur', 'Total Bersih', 'Profit'],
            $detail[0]
        );
        $rowsByInvoice = collect(array_slice($detail, 1))->keyBy(fn ($row) => $row[1]);
        $this->assertCount(2, $rowsByInvoice);
        $this->assertEquals(40_000, $rowsByInvoice[$first->invoice][6]);
        $this->assertEquals(0, $rowsByInvoice[$first->invoice][7]);
        $this->assertEquals(40_000, $rowsByInvoice[$first->invoice][8]);
        $this->assertEquals(20_000, $rowsByInvoice[$first->invoice][9]);
        $this->assertEquals(20_000, $rowsByInvoice[$second->invoice][6]);
        $this->assertEquals(10_000, $rowsByInvoice[$second->invoice][9]);

        $produk = $spreadsheet->getSheetByName('Produk')->toArray();
        $this->assertSame(
            ['No', 'Invoice', 'Tanggal', 'Pelanggan', 'Kasir', 'Nama Produk', 'Item / Qty', 'Total', 'Retur', 'Total Bersih', 'Profit'],
            $produk[0]
        );
        $produkByInvoice = collect(array_slice($produk, 1))->keyBy(fn ($row) => $row[1]);
        $this->assertCount(2, $produkByInvoice);
        $this->assertSame('2026-05-01 08:00:00', $produkByInvoice[$first->invoice][2]);
        $this->assertSame('Pelanggan Export', $produkByInvoice[$first->invoice][3]);
        $this->assertSame('Kasir Export', $produkByInvoice[$first->invoice][4]);
        $this->assertSame('Produk Export', $produkByInvoice[$first->invoice][5]);
        $this->assertEquals(2, $produkByInvoice[$first->invoice][6]);
        $this->assertEquals(40_000, $produkByInvoice[$first->invoice][7]);
        $this->assertEquals(0, $produkByInvoice[$first->invoice][8]);
        $this->assertEquals(40_000, $produkByInvoice[$first->invoice][9]);
        $this->assertEquals(20_000, $produkByInvoice[$first->invoice][10]);
        $this->assertEquals(1, $produkByInvoice[$second->invoice][6]);
        $this->assertEquals(20_000, $produkByInvoice[$second->invoice][7]);
        $this->assertEquals(10_000, $produkByInvoice[$second->invoice][10]);
    }

    public function test_sales_report_export_respects_date_and_cashier_filters(): void
    {
        $category = Category::create(['name' => 'Kategori Filter', 'description' => 'Testing', 'image' => 'category.png']);
        $customer = Customer::create(['name' => 'Pelanggan Filter', 'no_telp' => '628180000002', 'address' => 'Jl. Filter 1']);
        $cashierA = User::factory()->create(['name' => 'Kasir A']);
        $cashierB = User::factory()->create(['name' => 'Kasir B']);
        $product = $this->createProduct($category, 'Produk Filter', 'EXP-002', 10_000, 20_000);

        $this->createTransaction($cashierA, $customer, Carbon::parse('2026-05-01 08:00:00'), $product, 2);
        $second = $this->createTransaction($cashierB, $customer, Carbon::parse('2026-05-02 14:30:00'), $product, 1);

        $response = $this->actingAs($this->user)->get(route('reports.sales.export', [
            'start_date' => '2026-05-02',
            'end_date' => '2026-05-02',
            'cashier_id' => $cashierB->id,
        ]));

        $response->assertOk();
        $this->assertStringContainsString('laporan-penjualan-2026-05-02_sd_2026-05-02-', $response->headers->get('Content-Disposition'));

        $spreadsheet = $this->parseExport([
            'start_date' => '2026-05-02',
            'end_date' => '2026-05-02',
            'cashier_id' => $cashierB->id,
        ]);

        $detail = $spreadsheet->getSheetByName('Detail')->toArray();
        $this->assertCount(2, $detail);
        $this->assertSame($second->invoice, $detail[1][1]);
        $this->assertSame('Kasir B', $detail[1][4]);

        // Sheet Produk ikut filter yang sama: hanya produk transaksi kedua.
        $produk = $spreadsheet->getSheetByName('Produk')->toArray();
        $this->assertCount(2, $produk);
        $this->assertSame($second->invoice, $produk[1][1]);
        $this->assertSame('Produk Filter', $produk[1][5]);
        $this->assertEquals(1, $produk[1][6]);

        $summaryRows = $spreadsheet->getSheetByName('Ringkasan')->toArray();
        $summary = [];
        foreach ($summaryRows as $row) {
            if (is_string($row[0] ?? null) && $row[0] !== '' && isset($row[1])) {
                $summary[$row[0]] = $row[1];
            }
        }
        $this->assertEquals(1, $summary['Jumlah Transaksi']);
        $this->assertEquals(20_000, $summary['Pendapatan Bersih']);
        $this->assertSame('2026-05-02 s.d. 2026-05-02', $summary['Periode']);
    }

    public function test_sales_report_export_nets_completed_returns_and_ignores_draft_returns(): void
    {
        $category = Category::create(['name' => 'Kategori Retur', 'description' => 'Testing', 'image' => 'category.png']);
        $customer = Customer::create(['name' => 'Pelanggan Retur', 'no_telp' => '628181111111', 'address' => 'Jl. Retur 1']);
        $cashier = User::factory()->create(['name' => 'Kasir Retur']);
        $product = $this->createProduct($category, 'Produk Retur', 'EXP-003', 10_000, 20_000);

        $completed = $this->createTransaction($cashier, $customer, Carbon::parse('2026-05-05 09:10:00'), $product, 2);
        $detail = $completed->refresh()->details->first();
        $this->createSalesReturn($completed, $detail, 1, SalesReturnStatus::Completed);
        $completed->profits()->create(['total' => -10_000]);

        $draft = $this->createTransaction($cashier, $customer, Carbon::parse('2026-05-06 10:00:00'), $product, 1);
        $draftDetail = $draft->refresh()->details->first();
        $this->createSalesReturn($draft, $draftDetail, 1, SalesReturnStatus::Draft);

        $spreadsheet = $this->parseExport();

        $detailRows = collect($spreadsheet->getSheetByName('Detail')->toArray())
            ->slice(1)
            ->keyBy(fn ($row) => $row[1]);

        // Transaksi retur selesai: Total 40.000, Retur 20.000, Total Bersih 20.000.
        $this->assertEquals(40_000, $detailRows[$completed->invoice][6]);
        $this->assertEquals(20_000, $detailRows[$completed->invoice][7]);
        $this->assertEquals(20_000, $detailRows[$completed->invoice][8]);
        // Transaksi retur draft: retur tidak dihitung.
        $this->assertEquals(20_000, $detailRows[$draft->invoice][6]);
        $this->assertEquals(0, $detailRows[$draft->invoice][7]);
        $this->assertEquals(20_000, $detailRows[$draft->invoice][8]);

        $summaryRows = $spreadsheet->getSheetByName('Ringkasan')->toArray();
        $summary = [];
        foreach ($summaryRows as $row) {
            if (is_string($row[0] ?? null) && $row[0] !== '' && isset($row[1])) {
                $summary[$row[0]] = $row[1];
            }
        }
        // Pendapatan neto: 20.000 + 20.000; profit: (20.000 - 10.000) + 10.000.
        $this->assertEquals(40_000, $summary['Pendapatan Bersih']);
        $this->assertEquals(20_000, $summary['Total Profit']);
        $this->assertEquals(2, $summary['Item Terjual']);
        $this->assertEquals(2, $summary['Jumlah Transaksi']);
    }

    public function test_sales_report_export_produk_sheet_lists_each_sold_product_with_returns_discount_and_profit(): void
    {
        $category = Category::create(['name' => 'Kategori Produk', 'description' => 'Testing', 'image' => 'category.png']);
        $customer = Customer::create(['name' => 'Pelanggan Produk', 'no_telp' => '628182222222', 'address' => 'Jl. Produk 1']);
        $cashier = User::factory()->create(['name' => 'Kasir Produk']);
        $productA = $this->createProduct($category, 'Produk A', 'EXP-A', 10_000, 20_000);
        $productB = $this->createProduct($category, 'Produk B', 'EXP-B', 5_000, 15_000);

        // Satu transaksi, dua produk, diskon manual 6.000.
        $tx = $this->createTransactionWithItems($cashier, $customer, Carbon::parse('2026-05-10 09:00:00'), [
            [$productA, 2],
            [$productB, 1],
        ], 6000);

        // Retur selesai 1x Produk A + reversal profit seperti
        // CompleteSalesReturnAction: porsi profit baris yang diretur
        // (profit baris A 15.636, diretur separuh -> -7.818).
        $detailA = $tx->refresh()->details->firstWhere('product_id', $productA->id);
        $this->createSalesReturn($tx, $detailA, 1, SalesReturnStatus::Completed);
        $tx->profits()->create(['total' => -7_818]);

        // Retur draft Produk B: diabaikan.
        $detailB = $tx->refresh()->details->firstWhere('product_id', $productB->id);
        $this->createSalesReturn($tx, $detailB, 1, SalesReturnStatus::Draft);

        $spreadsheet = $this->parseExport();

        $produk = $spreadsheet->getSheetByName('Produk')->toArray();
        $this->assertSame(
            ['No', 'Invoice', 'Tanggal', 'Pelanggan', 'Kasir', 'Nama Produk', 'Item / Qty', 'Total', 'Retur', 'Total Bersih', 'Profit'],
            $produk[0]
        );
        $rows = collect(array_slice($produk, 1))->keyBy(fn ($row) => $row[1].'|'.$row[5]);
        $this->assertCount(2, $rows);

        // Produk A: Total 40.000, Retur 20.000, Bersih 20.000.
        // Profit baris = (40.000 - 4.364 diskon) - (10.000 x 2) = 15.636;
        // retur separuh membalik 7.818 -> neto 7.818.
        $rowA = $rows[$tx->invoice.'|Produk A'];
        $this->assertSame('2026-05-10 09:00:00', $rowA[2]);
        $this->assertSame('Pelanggan Produk', $rowA[3]);
        $this->assertSame('Kasir Produk', $rowA[4]);
        $this->assertEquals(2, $rowA[6]);
        $this->assertEquals(40_000, $rowA[7]);
        $this->assertEquals(20_000, $rowA[8]);
        $this->assertEquals(20_000, $rowA[9]);
        $this->assertEquals(7_818, $rowA[10]);

        // Produk B: Total 15.000, tanpa retur.
        // Profit = (15.000 - 1.636 diskon) - (5.000 x 1) = 8.364.
        $rowB = $rows[$tx->invoice.'|Produk B'];
        $this->assertEquals(1, $rowB[6]);
        $this->assertEquals(15_000, $rowB[7]);
        $this->assertEquals(0, $rowB[8]);
        $this->assertEquals(15_000, $rowB[9]);
        $this->assertEquals(8_364, $rowB[10]);

        // Jumlah profit per produk sama dengan Profit transaksi di Detail.
        $detail = collect($spreadsheet->getSheetByName('Detail')->toArray())
            ->slice(1)
            ->keyBy(fn ($row) => $row[1]);
        $this->assertEquals(16_182, $detail[$tx->invoice][9]);
        $this->assertEquals($detail[$tx->invoice][9], $rowA[10] + $rowB[10]);
    }

    public function test_sales_report_export_forbidden_without_permission(): void
    {
        $userWithoutPermission = User::factory()->create(['name' => 'Tanpa Izin']);
        $userWithoutPermission->markEmailAsVerified();

        $this->actingAs($userWithoutPermission)
            ->get(route('reports.sales.export'))
            ->assertForbidden();
    }

    /**
     * Bangun file .xlsx lewat export class yang sama dengan controller,
     * lalu baca kembali dengan PhpSpreadsheet.
     */
    protected function parseExport(array $filters = []): Spreadsheet
    {
        $filters = array_merge([
            'start_date' => $filters['start_date'] ?? null,
            'end_date' => $filters['end_date'] ?? null,
            'invoice' => $filters['invoice'] ?? null,
            'cashier_id' => $filters['cashier_id'] ?? null,
            'customer_id' => $filters['customer_id'] ?? null,
            'warehouse_id' => $filters['warehouse_id'] ?? null,
        ], $filters);

        $warehouseIds = collect([$this->warehouse->id]);
        $exportData = app(SalesReportQuery::class)->exportData($filters, $warehouseIds);

        $periodLabel = ($filters['start_date'] && $filters['end_date'])
            ? $filters['start_date'].' s.d. '.$filters['end_date']
            : 'Semua periode';

        $binary = Excel::raw(new SalesReportExport($exportData, $periodLabel), \Maatwebsite\Excel\Excel::XLSX);

        $path = tempnam(sys_get_temp_dir(), 'sales-export-').'.xlsx';
        file_put_contents($path, $binary);

        return IOFactory::load($path);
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

    /**
     * Transaksi multi-produk dengan diskon manual; baris profit dibuat
     * dengan rumus yang sama seperti CheckoutService (alokasi diskon
     * proporsional per baris).
     */
    private function createTransactionWithItems(User $cashier, Customer $customer, Carbon $createdAt, array $items, int $discount = 0): Transaction
    {
        $lines = [];
        $subtotal = 0;
        foreach ($items as [$product, $qty]) {
            $lineTotal = $product->sell_price * $qty;
            $lines[] = [$product, $qty, $lineTotal];
            $subtotal += $lineTotal;
        }
        $grandTotal = $subtotal - $discount;

        $transaction = Transaction::create([
            'cashier_id' => $cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-'.strtoupper((string) str()->random(8)),
            'cash' => $grandTotal,
            'change' => 0,
            'discount' => $discount,
            'grand_total' => $grandTotal,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $transaction->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->saveQuietly();

        foreach ($lines as [$product, $qty, $lineTotal]) {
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

            $allocated = (int) round($discount * $lineTotal / max(1, $subtotal));
            $transaction->profits()->create([
                'total' => ($lineTotal - $allocated) - ($product->buy_price * $qty),
            ]);
        }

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
