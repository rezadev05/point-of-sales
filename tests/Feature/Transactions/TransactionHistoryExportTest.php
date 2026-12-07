<?php

namespace Tests\Feature\Transactions;

use App\Exports\TransactionHistoryExport;
use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Transactions\TransactionIndexQuery;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class TransactionHistoryExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

        $this->manager = User::where('email', 'manager@gmail.com')->firstOrFail();
        $this->manager->markEmailAsVerified();

        $this->cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $this->cashier->markEmailAsVerified();
    }

    public function test_history_export_downloads_xlsx_without_filters(): void
    {
        $paid = $this->makeTransaction(['invoice' => 'TRX-EXP-ONE']);
        $payLater = $this->makeTransaction([
            'invoice' => 'TRX-EXP-TWO',
            'payment_method' => 'pay_later',
            'payment_status' => 'pending',
        ]);

        $response = $this->actingAs($this->admin)->get(route('transactions.history.export'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('riwayat-transaksi-semua-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));

        $spreadsheet = $this->parseExport($this->admin);

        $this->assertSame(['Riwayat Transaksi'], $spreadsheet->getSheetNames());

        $rows = $spreadsheet->getActiveSheet()->toArray();
        $this->assertSame(
            ['No', 'Invoice', 'Tanggal', 'Kasir', 'Pelanggan', 'Item', 'Metode Pembayaran', 'Total', 'Status'],
            $rows[0]
        );

        $rowsByInvoice = collect(array_slice($rows, 1))->keyBy(fn ($row) => $row[1]);
        $this->assertCount(2, $rowsByInvoice);
        $this->assertEquals(10_000, $rowsByInvoice[$paid->invoice][7]);
        $this->assertSame('Lunas', $rowsByInvoice[$paid->invoice][8]);
        $this->assertSame('cash', $rowsByInvoice[$paid->invoice][6]);
        $this->assertSame('Piutang', $rowsByInvoice[$payLater->invoice][8]);
    }

    public function test_history_export_respects_invoice_and_date_filters(): void
    {
        $old = $this->makeTransaction(['invoice' => 'TRX-HIST-OLD']);
        $old->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();

        $recent = $this->makeTransaction(['invoice' => 'TRX-HIST-RECENT']);

        $response = $this->actingAs($this->admin)->get(route('transactions.history.export', [
            'invoice' => 'RECENT',
            'start_date' => now()->subDays(5)->toDateString(),
        ]));

        $response->assertOk();
        $this->assertStringContainsString('riwayat-transaksi-mulai_', $response->headers->get('Content-Disposition'));

        $spreadsheet = $this->parseExport($this->admin, [
            'invoice' => 'RECENT',
            'start_date' => now()->subDays(5)->toDateString(),
        ]);

        $rows = $spreadsheet->getActiveSheet()->toArray();
        $this->assertCount(2, $rows);
        $this->assertSame($recent->invoice, $rows[1][1]);
    }

    public function test_history_export_filters_by_warehouse(): void
    {
        $outletA = Outlet::create(['code' => 'OUT-A', 'name' => 'Outlet A', 'is_active' => true, 'is_sales_enabled' => true]);
        $outletB = Outlet::create(['code' => 'OUT-B', 'name' => 'Outlet B', 'is_active' => true, 'is_sales_enabled' => true]);
        $warehouseA = $this->makeWarehouse('WH-OUT-A', $outletA);
        $warehouseB = $this->makeWarehouse('WH-OUT-B', $outletB);

        $inA = $this->makeTransaction(['invoice' => 'TRX-WH-A', 'warehouse_id' => $warehouseA->id]);
        $this->makeTransaction(['invoice' => 'TRX-WH-B', 'warehouse_id' => $warehouseB->id]);

        $response = $this->actingAs($this->admin)->get(route('transactions.history.export', [
            'warehouse_id' => $warehouseA->id,
        ]));

        $response->assertOk();

        $spreadsheet = $this->parseExport($this->admin, ['warehouse_id' => $warehouseA->id]);

        $rows = $spreadsheet->getActiveSheet()->toArray();
        $this->assertCount(2, $rows);
        $this->assertSame($inA->invoice, $rows[1][1]);
    }

    public function test_history_export_limits_non_super_admin_to_own_transactions(): void
    {
        $this->makeTransaction(['invoice' => 'TRX-ADMIN', 'cashier_id' => $this->admin->id]);
        $own = $this->makeTransaction(['invoice' => 'TRX-MANAGER', 'cashier_id' => $this->manager->id]);

        // Manager punya permission export (role manager), tapi hanya
        // boleh melihat transaksinya sendiri.
        $response = $this->actingAs($this->manager)->get(route('transactions.history.export'));

        $response->assertOk();

        $spreadsheet = $this->parseExport($this->manager);

        $rows = $spreadsheet->getActiveSheet()->toArray();
        $this->assertCount(2, $rows);
        $this->assertSame($own->invoice, $rows[1][1]);
    }

    public function test_history_export_forbidden_without_permission(): void
    {
        // Kasir punya transactions-access, tapi tidak punya
        // transactions-history-export.
        $this->actingAs($this->cashier)
            ->get(route('transactions.history.export'))
            ->assertForbidden();
    }

    /**
     * Bangun file .xlsx lewat export class yang sama dengan controller,
     * lalu baca kembali dengan PhpSpreadsheet.
     */
    protected function parseExport(User $user, array $filters = []): Spreadsheet
    {
        $filters = array_merge([
            'invoice' => $filters['invoice'] ?? null,
            'start_date' => $filters['start_date'] ?? null,
            'end_date' => $filters['end_date'] ?? null,
            'warehouse_id' => $filters['warehouse_id'] ?? null,
        ], $filters);

        $rows = app(TransactionIndexQuery::class)->historyExportRows($user, $filters);

        $binary = Excel::raw(new TransactionHistoryExport($rows), \Maatwebsite\Excel\Excel::XLSX);

        $path = tempnam(sys_get_temp_dir(), 'history-export-').'.xlsx';
        file_put_contents($path, $binary);

        return IOFactory::load($path);
    }

    private function makeTransaction(array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'invoice' => 'INV-'.Str::upper(Str::random(10)),
            'cashier_id' => $this->admin->id,
            'cash' => 10000,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 10000,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ], $overrides));
    }

    private function makeWarehouse(string $code, ?Outlet $outlet = null): Warehouse
    {
        return Warehouse::create([
            'outlet_id' => $outlet?->id,
            'code' => $code,
            'name' => 'Gudang '.$code,
            'type' => $outlet ? 'branch' : 'main',
            'is_active' => true,
        ]);
    }
}
