<?php

namespace Tests\Feature\Documents;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReceiptPdfOldStyleTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_pdf_58_and_80_render_old_style_valid_pdf(): void
    {
        $outlet = Outlet::create(['code' => 'RPS', 'name' => 'Receipt PDF Outlet']);
        $warehouse = Warehouse::create([
            'code' => 'WH-RPS',
            'name' => 'Warehouse Receipt PDF',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $outlet->id,
        ]);
        $user = User::factory()->create(['name' => 'Kasir Uji']);
        $user->markEmailAsVerified();
        $user->outlets()->attach($outlet->id, ['is_default' => true]);
        $user->givePermissionTo(Permission::firstOrCreate([
            'name' => 'transactions-access',
            'guard_name' => 'web',
        ]));
        Setting::setForOutlet('store_name', 'D Celup Uji', $outlet);
        Setting::setForOutlet('store_phone', '0812000000', $outlet);

        $category = Category::create(['name' => 'Ayam', 'description' => '', 'image' => '']);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => '',
            'barcode' => 'AYM-TEST-001',
            'sku' => 'AYM-TEST-001',
            'title' => 'Ayam Crispy Uji',
            'description' => '',
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
        $transaction = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $warehouse->id,
            'invoice' => 'INV-RPS-001',
            'cash' => 50000,
            'change' => 24000,
            'discount' => 0,
            'grand_total' => 26000,
            'total' => 26000,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => 2,
            'price' => 26000,
            'unit_price' => 13000,
        ]);

        foreach (['58' => 164.4, '80' => 226.8] as $size => $expectedWidth) {
            $response = $this->actingAs($user)
                ->get(route('pdf.transactions.receipt', [$transaction->invoice, $size]))
                ->assertOk();
            $content = $response->getContent();
            $this->assertStringStartsWith('%PDF', $content);
            $this->assertGreaterThan(2000, strlen($content));
            // Lebar kertas sesuai ukuran, tinggi mengikuti isi (bukan tetap 800pt).
            $this->assertSame(1, preg_match('/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([\d.]+)\s+([\d.]+)\s*\]/', $content, $m), "MediaBox {$size}mm tidak ditemukan");
            $this->assertEqualsWithDelta($expectedWidth, (float) $m[1], 0.1);
            $this->assertLessThan(800, (float) $m[2]);
        }

        // Isi kunci gaya POS lama ada di HTML template kedua ukuran.
        foreach (['58', '80'] as $size) {
            $html = view("pdf.receipt_{$size}", [
                'transaction' => $transaction->load(['details.product', 'details.modifiers', 'cashier', 'customer', 'adjustments']),
                'store' => ['name' => 'D Celup Uji', 'logo_data' => null, 'address' => '', 'phone' => '0812000000', 'email' => '', 'website' => ''],
                'receipt' => ['footer_text' => 'Terima kasih sudah mampir'],
                'qris' => null,
                'barcode' => 'data:image/png;base64,',
            ])->render();
            $this->assertStringContainsString('Courier New', $html);
            $this->assertStringContainsString('D Celup Uji', $html);
            $this->assertStringContainsString('Ayam Crispy Uji', $html);
            $this->assertStringContainsString('2x @', $html);
            $this->assertStringContainsString('TOTAL', $html);
            $this->assertStringContainsString('Terima kasih sudah mampir', $html);
            $this->assertStringContainsString($size === '58' ? str_repeat('-', 24) : str_repeat('=', 32), $html);
        }
    }
}
