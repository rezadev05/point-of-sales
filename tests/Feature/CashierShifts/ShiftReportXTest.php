<?php

namespace Tests\Feature\CashierShifts;

use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ShiftReportXTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate([
            'name' => 'cashier-shifts-access',
            'guard_name' => 'web',
        ]);

        $this->cashier = User::factory()->create(['name' => 'John Doe']);
        $this->cashier->givePermissionTo('cashier-shifts-access');

        $this->customer = Customer::create([
            'name' => 'Customer Laporan X',
            'no_telp' => '0812000001',
            'address' => 'Alamat Laporan X',
        ]);
    }

    public function test_open_shift_report_x_shows_live_sales_instead_of_zero(): void
    {
        // Kolom ringkasan masih default 0 seperti shift yang sedang berjalan:
        // ringkasan baru disimpan saat shift ditutup.
        $shift = CashierShift::create([
            'user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'opened_at' => now(),
            'opening_cash' => 100_000,
            'expected_cash' => 100_000,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        $cashTransaction = $this->createTransaction($shift, 'cash', 60_000);
        $this->createTransaction($shift, 'qris', 9_000);

        SalesReturn::create([
            'code' => 'SR-X-'.Str::upper(Str::random(6)),
            'transaction_id' => $cashTransaction->id,
            'customer_id' => $this->customer->id,
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $shift->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => 10_000,
            'credited_amount' => 0,
            'total_return_amount' => 10_000,
            'completed_at' => now(),
        ]);

        $response = $this->actingAs($this->cashier)
            ->get(route('cashier-shifts.report', [$shift, 'x']));

        $response->assertOk();
        $response->assertSee('LAPORAN X');
        $response->assertSee('Penjualan Tunai');
        $response->assertSee('60.000');
        $response->assertSee('Penjualan Non Tunai');
        $response->assertSee('9.000');
        $response->assertSee('Retur Tunai');
        $response->assertSee('-10.000');
        $response->assertSee('MODAL AWAL');
        $response->assertSee('100.000');
        // Expected cash: 100.000 modal + 60.000 tunai - 10.000 retur tunai.
        $response->assertSee('EXPECTED CASH');
        $response->assertSee('150.000');

        $content = $response->getContent();
        $this->assertMatchesRegularExpression('/Total Transaksi\s+2/', $content);
        $this->assertMatchesRegularExpression('/Total Retur\s+1/', $content);
    }

    public function test_closed_shift_report_z_keeps_final_snapshot(): void
    {
        $shift = CashierShift::create([
            'user_id' => $this->cashier->id,
            'opened_by' => $this->cashier->id,
            'opened_at' => now()->subHours(8),
            'closed_at' => now(),
            'opening_cash' => 100_000,
            'expected_cash' => 223_000,
            'actual_cash' => 223_000,
            'cash_sales_total' => 123_000,
            'non_cash_sales_total' => 45_000,
            'cash_refund_total' => 0,
            'non_cash_refund_total' => 0,
            'transactions_count' => 7,
            'sales_returns_count' => 0,
            'cash_difference' => 0,
            'status' => CashierShift::STATUS_CLOSED,
        ]);

        // Transaksi yang tercatat belakangan tidak mengubah snapshot final.
        $this->createTransaction($shift, 'cash', 999_000);

        $response = $this->actingAs($this->cashier)
            ->get(route('cashier-shifts.report', [$shift, 'z']));

        $response->assertOk();
        $response->assertSee('LAPORAN Z');
        $response->assertSee('123.000');
        $response->assertSee('45.000');
        $response->assertSee('223.000');
        $response->assertDontSee('999.000');
        $this->assertMatchesRegularExpression('/Total Transaksi\s+7/', $response->getContent());

        // Label Kasir/Gudang/Buka/Tutup mentok kiri, isinya mentok kanan
        // (lebar penuh 48 karakter laporan 80mm).
        $content = $response->getContent();
        $this->assertMatchesRegularExpression('/^Kasir:\s+John Doe$/m', $content);
        $this->assertMatchesRegularExpression('/^Gudang:\s+-$/m', $content);
        $this->assertMatchesRegularExpression('/^Buka:\s+\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/m', $content);
        $this->assertMatchesRegularExpression('/^Tutup:\s+\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/m', $content);
        foreach (['Kasir:', 'Gudang:', 'Buka:', 'Tutup:'] as $label) {
            $this->assertSame(1, preg_match('/^'.preg_quote($label, '/').'.*$/m', $content, $match));
            $this->assertSame(48, mb_strlen($match[0]), "Baris {$label} harus selebar penuh 48 karakter.");
        }
    }

    private function createTransaction(CashierShift $shift, string $method, int $grandTotal): Transaction
    {
        return Transaction::create([
            'cashier_id' => $this->cashier->id,
            'cashier_shift_id' => $shift->id,
            'customer_id' => $this->customer->id,
            'invoice' => 'TRX-X-'.Str::upper(Str::random(8)),
            'cash' => $method === 'cash' ? $grandTotal : 0,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => $grandTotal,
            'payment_method' => $method,
            'payment_status' => 'paid',
        ]);
    }
}
