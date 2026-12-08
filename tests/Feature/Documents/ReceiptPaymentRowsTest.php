<?php

namespace Tests\Feature\Documents;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Baris Bayar di struk PDF 58/80mm.
 *
 * Regresi laporan Reza 2026-12-08: transaksi QRIS Dinamis lunas
 * (cash 0, tanpa tender) menampilkan "Bayar (QRIS) Rp 0" di halaman
 * print; PDF punya masalah sekelas: transfer bank menampilkan
 * "Bayar (BANK_TRANSFER) Rp 0", dan split payment hanya menampilkan
 * satu baris "Bayar (SPLIT)" tanpa rincian tipe pembayarannya.
 */
class ReceiptPaymentRowsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $outlet = Outlet::create(['code' => 'RPR', 'name' => 'Receipt Payment Outlet']);
        $this->warehouse = Warehouse::create([
            'code' => 'WH-RPR',
            'name' => 'Warehouse Receipt Payment',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $outlet->id,
        ]);
        $this->user = User::factory()->create(['name' => 'Kasir Uji']);
        $this->user->markEmailAsVerified();
        $this->user->outlets()->attach($outlet->id, ['is_default' => true]);
        $this->user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'transactions-access',
            'guard_name' => 'web',
        ]));

        $category = Category::create(['name' => 'Ayam', 'description' => '', 'image' => '']);
        $this->product = Product::create([
            'category_id' => $category->id,
            'image' => '',
            'barcode' => 'AYM-RPR-001',
            'sku' => 'AYM-RPR-001',
            'title' => 'Ayam Crispy Original',
            'description' => '',
            'buy_price' => 8000,
            'sell_price' => 9000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
    }

    public function test_qris_paid_without_tenders_shows_total_on_both_sizes(): void
    {
        $tx = $this->makeTransaction(['payment_method' => 'qris', 'cash' => 0]);

        foreach (['58', '80'] as $size) {
            $html = $this->renderReceipt($tx, $size);
            $this->assertStringContainsString('Bayar (QRIS)', $html);
            $this->assertStringContainsString($this->price(9000, $size), $html);
            $this->assertStringNotContainsString($this->price(0, $size), $html);
        }
    }

    public function test_bank_transfer_paid_without_tenders_shows_total_and_proper_label(): void
    {
        $tx = $this->makeTransaction(['payment_method' => 'bank_transfer', 'cash' => 0]);

        foreach (['58', '80'] as $size) {
            $html = $this->renderReceipt($tx, $size);
            $this->assertStringContainsString('Bayar (TRANSFER BANK)', $html);
            $this->assertStringContainsString($this->price(9000, $size), $html);
            $this->assertStringNotContainsString('BANK_TRANSFER', $html);
        }
    }

    public function test_split_with_tenders_lists_each_payment_type(): void
    {
        $tx = $this->makeTransaction(['payment_method' => 'split', 'cash' => 5000]);
        $tx->tenders()->createMany([
            ['method' => 'cash', 'amount' => 5000, 'cash_received' => 5000, 'change' => 0, 'payment_status' => 'paid'],
            ['method' => 'qris', 'amount' => 4000, 'payment_status' => 'paid'],
        ]);
        $tx->load('tenders');

        foreach (['58', '80'] as $size) {
            $html = $this->renderReceipt($tx, $size);
            $this->assertStringContainsString('TUNAI', $html);
            $this->assertStringContainsString($this->price(5000, $size), $html);
            $this->assertStringContainsString('QRIS', $html);
            $this->assertStringContainsString($this->price(4000, $size), $html);
            $this->assertStringNotContainsString('Bayar (SPLIT)', $html);
        }
    }

    public function test_cash_shows_cash_received_and_change(): void
    {
        $tx = $this->makeTransaction(['payment_method' => 'cash', 'cash' => 15000, 'change' => 6000]);

        foreach (['58', '80'] as $size) {
            $html = $this->renderReceipt($tx, $size);
            $this->assertStringContainsString('Bayar (TUNAI)', $html);
            $this->assertStringContainsString($this->price(15000, $size), $html);
            $this->assertStringContainsString('Kembali', $html);
            $this->assertStringContainsString($this->price(6000, $size), $html);
        }
    }

    public function test_split_receipt_pdf_endpoint_returns_valid_pdf(): void
    {
        $tx = $this->makeTransaction(['payment_method' => 'split', 'cash' => 5000]);
        $tx->tenders()->createMany([
            ['method' => 'cash', 'amount' => 5000, 'cash_received' => 5000, 'change' => 0, 'payment_status' => 'paid'],
            ['method' => 'qris', 'amount' => 4000, 'payment_status' => 'paid'],
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('pdf.transactions.receipt', [$tx->invoice, '80']))
            ->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    private function makeTransaction(array $attrs): Transaction
    {
        $tx = Transaction::create(array_merge([
            'cashier_id' => $this->user->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'INV-RPR-'.strtoupper((string) str()->random(6)),
            'cash' => 0,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 9000,
            'payment_method' => 'qris',
            'payment_status' => 'paid',
        ], $attrs));
        $tx->details()->create([
            'product_id' => $this->product->id,
            'qty' => 1,
            'price' => 9000,
            'unit_price' => 9000,
        ]);

        return $tx->load(['details.product', 'details.modifiers', 'cashier', 'customer', 'adjustments', 'tenders']);
    }

    private function renderReceipt(Transaction $tx, string $size): string
    {
        return view("pdf.receipt_{$size}", [
            'transaction' => $tx,
            'store' => ['name' => 'Probe', 'logo_data' => null, 'address' => '', 'phone' => '', 'email' => '', 'website' => ''],
            'receipt' => ['footer_text' => ''],
            'qris' => null,
            'barcode' => 'data:image/png;base64,',
        ])->render();
    }

    /** 58mm "Rp9.000" tanpa spasi, 80mm "Rp 9.000". */
    private function price(int $amount, string $size): string
    {
        return ($size === '58' ? 'Rp' : 'Rp ').number_format($amount, 0, ',', '.');
    }
}
