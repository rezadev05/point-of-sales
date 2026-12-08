<?php

namespace Tests\Feature\Transactions;

use App\Actions\SalesReturn\CompleteSalesReturnAction;
use App\Models\Cart;
use App\Models\Category;
use App\Models\DineArea;
use App\Models\DineBill;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Queries\Reports\SalesInsightsQuery;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\DineBillSettlementService;
use App\Services\DineSessionService;
use App\Services\ThermalPrintService;
use App\Support\Checkout\CheckoutContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Qty modifier adalah jumlah total per baris, tidak ikut skala qty
 * produk. Contoh Reza: Ayam Crispy BBQ Rp13.000 qty 2 + ekstra
 * Saus BBQ Rp4.000 qty 2 = Rp34.000 (bukan Rp42.000).
 */
class ModifierQtyTotalPerLineTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashier;

    protected Warehouse $warehouse;

    protected Product $product;

    protected Modifier $modifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $category = Category::create(['name' => 'Ayam']);
        $this->product = Product::create([
            'title' => 'Ayam Crispy BBQ',
            'sku' => 'SKU-BBQ-'.uniqid(),
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 100,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-BBQ-'.uniqid(),
            'description' => 'test',
            'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 100]);

        $group = ModifierGroup::create([
            'name' => 'Ekstra', 'selection_type' => 'multiple',
            'is_required' => false, 'is_active' => true, 'sort_order' => 0,
        ]);
        $this->modifier = Modifier::create([
            'modifier_group_id' => $group->id,
            'name' => 'Saus BBQ',
            'price_delta' => 4000,
            'cost_delta' => 1000,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $this->product->modifierGroups()->attach($group->id, ['sort_order' => 0]);

        app(CashierShiftService::class)->openShift(
            $this->cashier, $this->cashier, 0, null, $this->warehouse->id
        );
    }

    private function checkout(int $productQty): Transaction
    {
        $cart = Cart::create([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'conversion_factor' => 1,
            'qty' => $productQty,
            'price' => 13000 * $productQty + 8000,
        ]);
        $cart->modifiers()->create([
            'modifier_id' => $this->modifier->id,
            'modifier_group_id' => $this->modifier->modifier_group_id,
            'group_name' => 'Ekstra',
            'name' => 'Saus BBQ',
            'price_delta' => 4000,
            'cost_delta' => 1000,
            'qty' => 2,
        ]);

        return app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id,
            customer: null,
            voucher: null,
            manualDiscount: 0,
            shippingCost: 0,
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

    public function test_contoh_reza_qty_produk_2_total_34000(): void
    {
        $transaction = $this->checkout(2);

        $this->assertSame(34000, (int) $transaction->grand_total);
        $detail = $transaction->details()->first();
        $this->assertSame(34000, (int) $detail->price);
        $this->assertSame(13000, (int) $detail->base_unit_price);
        $this->assertSame(13000, (int) $detail->unit_price);
        // Profit: 34.000 - modal produk 16.000 - modal modifier
        // total 2.000 (tidak dikali qty produk) = 16.000.
        $this->assertSame(16000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
    }

    public function test_variasi_qty_produk_1_dan_3(): void
    {
        $this->assertSame(21000, (int) $this->checkout(1)->grand_total);
        $this->assertSame(47000, (int) $this->checkout(3)->grand_total);
    }

    public function test_keranjang_dan_ubah_qty_produk_tidak_mengubah_qty_modifier(): void
    {
        $this->actingAs($this->cashier);

        $this->post(route('transactions.addToCart'), [
            'product_id' => $this->product->id,
            'qty' => 2,
            'modifiers' => [['id' => $this->modifier->id, 'qty' => 2]],
        ])->assertRedirect();

        $cart = Cart::where('cashier_id', $this->cashier->id)->firstOrFail();
        $this->assertSame(34000, (int) $cart->price);

        $this->patch(route('transactions.updateCart', $cart->id), ['qty' => 3])
            ->assertRedirect();

        $cart->refresh();
        $this->assertSame(47000, (int) $cart->price);
        $this->assertSame(2, (int) $cart->modifiers()->first()->qty);
    }

    public function test_struk_menampilkan_modifier_x2_total_8000(): void
    {
        $transaction = $this->checkout(2);

        $text = app(ThermalPrintService::class)->generateReceiptText($transaction, '80mm');

        $this->assertStringContainsString('Saus BBQ x2 (+8.000)', $text);
        $this->assertStringContainsString('2x @ 13.000', $text);
        $this->assertStringContainsString('34.000', $text);
    }

    public function test_retur_sebagian_dan_penuh_menyisakan_nol(): void
    {
        $transaction = $this->checkout(2);
        $detail = $transaction->details()->first();

        foreach ([1, 2] as $seq) {
            $salesReturn = SalesReturn::create([
                'code' => 'SR-BBQ-00'.$seq,
                'transaction_id' => $transaction->id,
                'warehouse_id' => $this->warehouse->id,
                'cashier_id' => $this->cashier->id,
                'status' => 'draft',
                'return_type' => 'refund_cash',
                'refund_amount' => 17000,
                'total_return_amount' => 17000,
            ]);
            $salesReturn->items()->create([
                'transaction_detail_id' => $detail->id,
                'product_id' => $this->product->id,
                'qty_sold' => 2,
                'qty_returned_before' => $seq - 1,
                'qty_return' => 1,
                'unit_price' => 17000,
                'subtotal' => 17000,
                'return_reason' => 'Barang rusak',
                'restock_to_inventory' => false,
            ]);
            app(CompleteSalesReturnAction::class)->execute($salesReturn, $this->cashier);

            if ($seq === 1) {
                // Retur 1 dari 2 membalik separuh baris termasuk
                // separuh modifiernya.
                $this->assertSame(8000, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
            }
        }

        $this->assertSame(0, (int) Profit::where('transaction_id', $transaction->id)->sum('total'));
        $summary = app(SalesInsightsQuery::class)->summary([
            'warehouse_ids' => collect([$this->warehouse->id]),
            'include_legacy' => true,
        ]);
        $this->assertSame(0, (int) $summary['revenue_total']);
        $this->assertSame(0, (int) $summary['profit_total']);
    }

    public function test_menu_tamu_total_34000(): void
    {
        $table = DiningTable::create([
            'name' => 'Meja BBQ', 'is_active' => true, 'capacity' => 4, 'sort_order' => 0,
        ]);

        $this->post('/dine/'.$table->token.'/order', [
            'items' => [[
                'product_id' => $this->product->id,
                'qty' => 2,
                'modifiers' => [['id' => $this->modifier->id, 'qty' => 2]],
            ]],
            'payment_option' => 'pay_at_counter',
        ])->assertRedirect();

        $order = DineOrder::with('items.modifiers')->sole();
        $this->assertSame(34000, (int) $order->subtotal);
        $item = $order->items->sole();
        $this->assertSame(13000, (int) $item->price);
        $this->assertSame(8000, (int) $item->modifier_total);
        $this->assertSame(34000, $item->lineTotal());
        $this->assertSame(2, (int) $item->modifiers->sole()->qty);
    }

    public function test_settlement_dine_in_total_dan_profit_34000(): void
    {
        $area = DineArea::create(['name' => 'Indoor', 'is_active' => true]);
        $table = DiningTable::create([
            'dine_area_id' => $area->id, 'name' => 'Meja Settle BBQ',
            'is_active' => true, 'capacity' => 4,
        ]);
        $session = app(DineSessionService::class)->open($table, 2, null, $this->cashier->id);
        $bill = DineBill::create([
            'dine_session_id' => $session->id, 'sequence' => 1,
            'status' => DineBill::STATUS_OPEN, 'subtotal' => 34000, 'grand_total' => 34000,
        ]);
        $order = DineOrder::create([
            'dine_table_id' => $table->id,
            'dine_session_id' => $session->id,
            'access_token' => 'bbq-'.uniqid(),
            'status' => DineOrder::STATUS_ACCEPTED,
            'source' => DineOrder::SOURCE_QR,
            'subtotal' => 34000,
        ]);
        $item = $order->items()->create([
            'dine_bill_id' => $bill->id,
            'product_id' => $this->product->id,
            'qty' => 2,
            'price' => 13000,
            'modifier_total' => 8000,
            'unit_cost' => 8000,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
        ]);
        $item->modifiers()->create([
            'modifier_id' => $this->modifier->id,
            'modifier_group_id' => $this->modifier->modifier_group_id,
            'group_name' => 'Ekstra',
            'name' => 'Saus BBQ',
            'price_delta' => 4000,
            'cost_delta' => 1000,
            'qty' => 2,
        ]);

        $result = app(DineBillSettlementService::class)
            ->settleCash($bill, $this->cashier->id, 34000);

        $this->assertSame(34000, $result->subtotal);
        $this->assertSame(34000, $result->grandTotal);
        $detail = $result->transaction->details()->first();
        $this->assertSame(34000, (int) $detail->price);
        $this->assertSame(13000, (int) $detail->unit_price);
        $this->assertSame(16000, (int) $result->transaction->profits()->sum('total'));
    }
}
