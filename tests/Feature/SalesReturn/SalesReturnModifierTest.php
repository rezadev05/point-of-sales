<?php

namespace Tests\Feature\SalesReturn;

use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\Reports\SalesInsightsQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SalesReturnModifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['transactions-access', 'sales-returns-access', 'sales-returns-create', 'sales-returns-complete'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    public function test_modifier_return_amounts_match_component_examples(): void
    {
        $user = $this->userWithPermissions();
        // Ayam 13.000 x2 + Saus BBQ 4.000 x2 = 34.000.
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);

        $cases = [
            // [qty produk, qty modifier, nominal]
            [0, 1, 4000],
            [1, 1, 17000],
            [1, 0, 13000],
            [2, 2, 34000],
            [0, 2, 8000],
            [2, 0, 26000],
        ];

        foreach ($cases as [$qtyProduct, $qtyModifier, $expected]) {
            $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
                'return_type' => 'refund_cash',
                'items' => [[
                    'transaction_detail_id' => $detail->id,
                    'qty_return' => $qtyProduct,
                    'return_reason' => 'Uji komponen',
                    'restock_to_inventory' => true,
                    'modifiers' => [[
                        'transaction_detail_modifier_id' => $modifier->id,
                        'qty_return' => $qtyModifier,
                    ]],
                ]],
            ])->assertSessionDoesntHaveErrors();

            $salesReturn = SalesReturn::latest('id')->first();
            $this->assertSame($expected, $salesReturn->total_return_amount, "produk {$qtyProduct} modifier {$qtyModifier}");
            $this->assertSame($expected, $salesReturn->refund_amount);
            // Draft tidak berdampak: stok dan profit belum berubah.
            $this->assertSame(10, Product::find($detail->product_id)->stock);
            $salesReturn->delete();
        }
    }

    public function test_modifier_only_return_completion_refund_profit_stock_and_revenue(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier, $product] = $this->createAyamTransaction($user);
        $this->openShift($user);

        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Saus kelebihan',
                'restock_to_inventory' => true,
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $item = $salesReturn->items()->with('modifiers')->first();
        $this->assertSame(0, $item->product_subtotal);
        $this->assertSame(4000, $item->modifier_subtotal);
        $this->assertSame('Saus BBQ', $item->modifiers->first()->name);
        $this->assertSame(4000, $item->modifiers->first()->price_delta);
        $this->assertSame(1000, $item->modifiers->first()->cost_delta);

        $this->actingAs($user)->post(route('sales-returns.complete', $salesReturn))
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(4000, $salesReturn->fresh()->refund_amount);
        // Modifier tidak menambah stok produk.
        $this->assertSame(10, $product->fresh()->stock);
        // Profit modifier per qty: 4.000 - modal 1.000 = 3.000 dibalik.
        $this->assertDatabaseHas('profits', [
            'transaction_id' => $transaction->id,
            'kind' => 'return',
            'total' => -3000,
        ]);
        // Pendapatan neto Insights: 34.000 - 4.000 = 30.000.
        $summary = app(SalesInsightsQuery::class)->summary(['warehouse_ids' => [], 'include_legacy' => true]);
        $this->assertSame(30000, (int) $summary['revenue_total']);
    }

    public function test_staged_modifier_returns_never_exceed_line_total(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);
        $this->openShift($user);

        $amounts = [];
        foreach ([[0, 1], [1, 1], [1, 0]] as [$qtyProduct, $qtyModifier]) {
            $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
                'return_type' => 'refund_cash',
                'items' => [[
                    'transaction_detail_id' => $detail->id,
                    'qty_return' => $qtyProduct,
                    'return_reason' => 'Bertahap',
                    'restock_to_inventory' => true,
                    'modifiers' => [[
                        'transaction_detail_modifier_id' => $modifier->id,
                        'qty_return' => $qtyModifier,
                    ]],
                ]],
            ])->assertSessionDoesntHaveErrors();
            $salesReturn = SalesReturn::latest('id')->first();
            $amounts[] = $salesReturn->total_return_amount;
            $this->actingAs($user)->post(route('sales-returns.complete', $salesReturn))
                ->assertSessionDoesntHaveErrors();
        }

        $this->assertSame([4000, 17000, 13000], $amounts);
        $this->assertSame(34000, array_sum($amounts));

        // Semua sudah habis: retur modifier lagi ditolak.
        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Kelebihan',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertInvalid(['items']);
    }

    public function test_modifier_validation_rejects_excess_and_foreign_modifier(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);
        [, , $foreignModifier] = $this->createAyamTransaction($user);

        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Melebihi sisa',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 3,
                ]],
            ]],
        ])->assertInvalid(['items']);

        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Modifier asing',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $foreignModifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertInvalid(['items']);

        $this->assertDatabaseCount('sales_returns', 0);
    }

    public function test_legacy_completed_return_limits_modifier_remaining_implicitly(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);

        // Retur lama selesai: Ayam x1 proporsional seluruh baris
        // 17.000, implisit sudah mencakup Saus x1.
        $legacy = SalesReturn::create([
            'code' => 'SR-LEGACY-MOD',
            'transaction_id' => $transaction->id,
            'customer_id' => $transaction->customer_id,
            'cashier_id' => $user->id,
            'status' => 'completed',
            'return_type' => 'refund_cash',
            'refund_amount' => 17000,
            'credited_amount' => 0,
            'total_return_amount' => 17000,
            'completed_at' => now(),
        ]);
        $legacy->items()->create([
            'transaction_detail_id' => $detail->id,
            'product_id' => $detail->product_id,
            'qty_sold' => 2,
            'qty_returned_before' => 0,
            'qty_return' => 1,
            'unit_price' => 17000,
            'subtotal' => 17000,
            'return_reason' => 'Retur lama',
            'restock_to_inventory' => true,
        ]);

        // Sisa modifier hanya 1.
        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Saus sisa',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 2,
                ]],
            ]],
        ])->assertInvalid(['items']);

        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Saus sisa',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame(4000, SalesReturn::latest('id')->first()->total_return_amount);
    }

    public function test_draft_modifier_selection_can_be_edited_and_permission_enforced(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);

        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Draft awal',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertSessionDoesntHaveErrors();
        $salesReturn = SalesReturn::first();

        $this->actingAs($user)->patch(route('sales-returns.update', $salesReturn), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 1,
                'return_reason' => 'Draft diubah',
                'restock_to_inventory' => true,
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 2,
                ]],
            ]],
        ])->assertSessionDoesntHaveErrors();

        $salesReturn->refresh();
        $this->assertSame(13000 + 8000, $salesReturn->total_return_amount);
        $this->assertSame(2, (int) $salesReturn->items()->first()->modifiers()->first()->qty_return);

        $noPermission = User::factory()->create();
        $this->actingAs($noPermission)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Tanpa izin',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertForbidden();
    }

    public function test_exclusive_tax_follows_returned_components(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);
        // PPN exclusive 10% dari 34.000 = 3.400 di luar harga baris.
        $detail->update(['tax_type' => 'exclusive', 'tax_rate' => 10, 'tax_amount' => 3400]);
        $transaction->update(['grand_total' => 37400, 'cash' => 37400]);

        // Retur Saus x1: 4.000 + porsi PPN 400 = 4.400.
        $this->actingAs($user)->post(route('sales-returns.store', $transaction), [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Saus + PPN',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertSessionDoesntHaveErrors();

        $salesReturn = SalesReturn::first();
        $this->assertSame(4400, $salesReturn->total_return_amount);
        $this->assertSame(400, $salesReturn->items()->first()->tax_amount);
    }

    public function test_api_modifier_return_is_consistent(): void
    {
        $user = $this->userWithPermissions();
        [$transaction, $detail, $modifier] = $this->createAyamTransaction($user);
        Sanctum::actingAs($user, ['sales-returns-access']);

        $this->postJson("/api/v1/sales-returns/{$transaction->id}", [
            'return_type' => 'refund_cash',
            'items' => [[
                'transaction_detail_id' => $detail->id,
                'qty_return' => 0,
                'return_reason' => 'Saus via API',
                'modifiers' => [[
                    'transaction_detail_modifier_id' => $modifier->id,
                    'qty_return' => 1,
                ]],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.total_return_amount', 4000)
            ->assertJsonPath('data.items.0.modifiers.0.name', 'Saus BBQ')
            ->assertJsonPath('data.items.0.modifiers.0.subtotal', 4000);
    }

    private function userWithPermissions(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo([
            'transactions-access',
            'sales-returns-access',
            'sales-returns-create',
            'sales-returns-complete',
        ]);

        return $user;
    }

    private function createAyamTransaction(User $user): array
    {
        $category = Category::create([
            'name' => 'Kategori '.Str::upper(Str::random(5)),
            'description' => 'Kategori pengujian',
            'image' => 'category.png',
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => 'product.png',
            'barcode' => 'BRCD-'.Str::upper(Str::random(10)),
            'sku' => 'SKU-'.Str::upper(Str::random(10)),
            'title' => 'Ayam Crispy BBQ',
            'description' => 'Produk uji.',
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
        $customer = Customer::create([
            'name' => 'Customer Test',
            'no_telp' => '08123456789',
            'address' => 'Jalan Test',
        ]);
        $transaction = Transaction::create([
            'cashier_id' => $user->id,
            'customer_id' => $customer->id,
            'invoice' => 'TRX-'.Str::upper(Str::random(8)),
            'cash' => 34000,
            'change' => 0,
            'discount' => 0,
            'shipping_cost' => 0,
            'grand_total' => 34000,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $detail = $transaction->details()->create([
            'product_id' => $product->id,
            'qty' => 2,
            'conversion_factor' => 1,
            'unit_price' => 13000,
            'price' => 34000,
            'unit_cost' => 8000,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'tax_amount' => 0,
        ]);
        $modifier = $detail->modifiers()->create([
            'group_name' => 'Saus',
            'name' => 'Saus BBQ',
            'price_delta' => 4000,
            'cost_delta' => 1000,
            'qty' => 2,
        ]);
        $transaction->profits()->create([
            'transaction_detail_id' => $detail->id,
            'kind' => 'line',
            'total' => 16000,
        ]);

        return [$transaction->fresh(['details', 'receivable']), $detail, $modifier, $product];
    }

    private function openShift(User $user): void
    {
        CashierShift::create([
            'user_id' => $user->id,
            'opened_by' => $user->id,
            'opened_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'status' => 'open',
        ]);
    }
}
