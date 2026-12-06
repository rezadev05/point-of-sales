<?php

namespace Tests\Feature\Transactions;

use App\Http\Resources\TransactionResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ThermalPrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReceiptModifierBuyGetQrTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['dashboard-access', 'transactions-access'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    private function transactionWithModifierAndBuyGet(User $cashier): Transaction
    {
        $category = Category::create(['name' => 'Ayam']);
        $product = Product::create([
            'image' => 'ayam.png',
            'barcode' => '8990001',
            'sku' => 'AYAM-1',
            'title' => 'Ayam Crispy Original',
            'description' => 'Ayam crispy',
            'category_id' => $category->id,
            'buy_price' => 8000,
            'sell_price' => 15000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);

        $transaction = Transaction::create([
            'invoice' => 'TRX-BXGY-1',
            'cashier_id' => $cashier->id,
            'discount' => 0,
            'grand_total' => 30000,
            'cash' => 0,
            'change' => 0,
            'payment_method' => 'qris',
            'qr_string' => '000201010212',
        ]);

        // Item get buy-x-get-y tidak tersimpan sebagai detail terpisah:
        // satu baris qty 3, discount_total = 1x harga dasar (gratis 1).
        $detail = $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => 3,
            'base_unit_price' => 15000,
            'unit_price' => 10000,
            'price' => 30000,
            'discount_total' => 15000,
            'pricing_rule_name' => 'Beli 2 Gratis 1',
            'pricing_rule_kind' => 'buy_x_get_y',
            'pricing_group_label' => 'Beli 2 Gratis 1',
        ]);
        $detail->modifiers()->create([
            'name' => 'Saus Mentai',
            'group_name' => 'Saus',
            'price_delta' => 2000,
        ]);

        return $transaction;
    }

    public function test_print_payload_contains_modifiers_and_inline_qr_svg(): void
    {
        $cashier = User::factory()->create();
        $cashier->markEmailAsVerified();
        $cashier->givePermissionTo(['dashboard-access', 'transactions-access']);
        $transaction = $this->transactionWithModifierAndBuyGet($cashier);

        $this->actingAs($cashier)
            ->get(route('transactions.print', $transaction->invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Transactions/Print')
                ->where('transaction.details.0.modifiers.0.name', 'Saus Mentai')
                ->where('transaction.details.0.pricing_rule_kind', 'buy_x_get_y')
                // QR disematkan data URI agar tampil tanpa fetch endpoint.
                ->where('transaction.qr_svg', fn ($value) => is_string($value)
                    && str_starts_with($value, 'data:image/svg+xml;base64,')));
    }

    public function test_thermal_text_and_pdf_partial_show_modifier_and_free_item(): void
    {
        $cashier = User::factory()->create();
        $transaction = $this->transactionWithModifierAndBuyGet($cashier)
            ->load(['details.product', 'details.modifiers', 'cashier', 'adjustments']);

        foreach (['58mm', '80mm'] as $paperSize) {
            $text = app(ThermalPrintService::class)->generateReceiptText($transaction, $paperSize);
            $this->assertStringContainsString('+ Saus Mentai', $text, $paperSize);
            $this->assertStringContainsString('+ Hadiah promo: 1x GRATIS', $text, $paperSize);
            $this->assertStringContainsString('Promo: Beli 2 Gratis 1', $text, $paperSize);
        }

        foreach (['58', '80'] as $size) {
            $html = view('pdf.partials.receipt_body', [
                'transaction' => $transaction,
                'store' => [
                    'name' => 'Dcelup', 'address' => '', 'phone' => '',
                    'email' => '', 'website' => '', 'logo_data' => null,
                ],
                'receipt' => ['footer_text' => 'Terima kasih'],
                'timezone' => 'Asia/Jakarta',
                'qris' => null,
                'barcode' => 'data:image/png;base64,x',
                'size' => $size,
            ])->render();

            $this->assertStringContainsString('+ Saus Mentai', $html, $size);
            $this->assertStringContainsString('+ Hadiah promo: 1x GRATIS', $html, $size);
        }
    }

    public function test_transaction_resource_exposes_modifiers_and_pricing_kind(): void
    {
        $cashier = User::factory()->create();
        $transaction = $this->transactionWithModifierAndBuyGet($cashier)
            ->load(['details.product', 'details.modifiers']);

        $data = (new TransactionResource($transaction))->toArray(Request::create('/'));

        $this->assertSame('buy_x_get_y', $data['details'][0]['pricing_rule_kind']);
        $this->assertSame('Saus Mentai', $data['details'][0]['modifiers'][0]['name']);
        $this->assertSame(2000, $data['details'][0]['modifiers'][0]['price_delta']);
    }
}
