<?php

namespace Tests\Feature\Transactions;

use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DineArea;
use App\Models\DineBill;
use App\Models\DineOrder;
use App\Models\DiningTable;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionField;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\DineBillSettlementService;
use App\Services\DineSessionService;
use App\Support\Checkout\CheckoutContext;
use App\Support\Dine\DineSettlementContext;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TransactionFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const STATIC_QRIS = '00020101021126610014ID.CO.QRIS.WWW0118936009153000000000020967801234567890303UMI5204541453033605802ID5912TOKO CONTOH6007JAKARTA61051011062070703A0163041234';

    protected User $admin;

    protected User $cashier;

    protected Warehouse $warehouse;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->cashier = User::where('email', 'cashier@gmail.com')->first();
        $this->cashier->markEmailAsVerified();

        $category = Category::create(['name' => 'Kategori Test']);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->product = Product::create([
            'title' => 'Produk Kolom',
            'sku' => 'SKU-FLD-'.uniqid(),
            'buy_price' => 5000,
            'sell_price' => 100000,
            'stock' => 10,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-FLD-'.uniqid(),
            'description' => 'test',
            'tax_rate' => 0,
            'category_id' => $category->id,
        ]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 10]);

        app(CashierShiftService::class)->openShift(
            $this->cashier, $this->cashier, 0, null, $this->warehouse->id
        );
    }

    private function makeField(array $overrides = []): TransactionField
    {
        return TransactionField::create([
            'name' => $overrides['name'] ?? 'Kolom',
            'type' => $overrides['type'] ?? 'add',
            'value_mode' => $overrides['value_mode'] ?? 'both',
            'is_visible' => $overrides['is_visible'] ?? true,
            'sort_order' => $overrides['sort_order'] ?? 10,
        ]);
    }

    private function checkout(?array $fields, array $overrides = []): Transaction
    {
        Cart::create([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'conversion_factor' => 1,
            'qty' => 1,
            'price' => 100000,
        ]);

        return app(CheckoutService::class)->execute(new CheckoutContext(
            userId: $this->cashier->id,
            customer: $overrides['customer'] ?? null,
            voucher: $overrides['voucher'] ?? null,
            manualDiscount: $overrides['manualDiscount'] ?? 0,
            shippingCost: 0,
            requestedRedeemPoints: 0,
            isPayLater: $overrides['isPayLater'] ?? false,
            dueDate: $overrides['dueDate'] ?? null,
            orderType: null,
            note: null,
            customerNpwp: null,
            isCashPayment: $overrides['isCashPayment'] ?? true,
            cashAmount: 1000000,
            paymentGateway: null,
            useTenders: $overrides['useTenders'] ?? false,
            tenderInput: $overrides['tenderInput'] ?? [],
            outlet: null,
            bankAccountId: null,
            fields: $fields,
        ))->transaction;
    }

    public function test_default_diskon_pajak_seeded_visible_both_modes(): void
    {
        $fields = TransactionField::ordered()->get();

        $this->assertSame(['Diskon', 'Pajak'], $fields->pluck('name')->all());
        $this->assertSame(['subtract', 'add'], $fields->pluck('type')->all());
        $this->assertSame(['both', 'both'], $fields->pluck('value_mode')->all());
        $this->assertSame(['discount', 'tax'], $fields->pluck('legacy_key')->all());
        $this->assertTrue($fields->every(fn ($field) => $field->is_visible));
        // Persis kemarin: Diskon default Rp, Pajak default %.
        $this->assertSame('nominal', $fields[0]->defaultMode());
        $this->assertSame('percent', $fields[1]->defaultMode());
    }

    public function test_admin_crud_and_reorder_with_permissions(): void
    {
        $this->actingAs($this->admin);

        $this->get(route('settings.transaction-fields.index'))->assertOk();
        $this->post(route('settings.transaction-fields.store'), [
            'name' => 'Biaya Layanan', 'type' => 'add',
            'value_mode' => 'both', 'is_visible' => true,
        ])->assertRedirect();
        $this->post(route('settings.transaction-fields.store'), [
            'name' => 'Potongan Member', 'type' => 'subtract',
            'value_mode' => 'percent', 'is_visible' => true,
        ])->assertRedirect();

        $fields = TransactionField::ordered()->get();
        $this->assertSame(
            ['Diskon', 'Pajak', 'Biaya Layanan', 'Potongan Member'],
            $fields->pluck('name')->all()
        );

        // Move last up.
        $this->post(route('settings.transaction-fields.reorder', $fields[3]->id), [
            'direction' => 'up',
        ])->assertRedirect();
        $this->assertSame(
            ['Diskon', 'Pajak', 'Potongan Member', 'Biaya Layanan'],
            TransactionField::ordered()->pluck('name')->all()
        );

        $biaya = $fields[2];
        $this->put(route('settings.transaction-fields.update', $biaya->id), [
            'name' => 'Service Charge', 'type' => 'add',
            'value_mode' => 'nominal', 'is_visible' => false,
        ])->assertRedirect();
        $updated = $biaya->fresh();
        $this->assertSame('Service Charge', $updated->name);
        $this->assertFalse($updated->is_visible);

        $this->delete(route('settings.transaction-fields.destroy', $biaya->id))
            ->assertRedirect();
        $this->assertSame(3, TransactionField::count());
    }

    public function test_cashier_cannot_manage_fields(): void
    {
        $field = $this->makeField();
        $this->actingAs($this->cashier);

        foreach (['access', 'create', 'update', 'delete', 'reorder'] as $action) {
            $this->assertFalse($this->cashier->can("transaction-fields-{$action}"));
        }

        $this->get(route('settings.transaction-fields.index'))->assertForbidden();
        $this->post(route('settings.transaction-fields.store'), [
            'name' => 'X', 'type' => 'add', 'value_mode' => 'both',
        ])->assertForbidden();
        $this->post(route('settings.transaction-fields.reorder', $field->id), [
            'direction' => 'up',
        ])->assertForbidden();
    }

    public function test_calculation_order_voucher_then_reducing_then_additive(): void
    {
        $customer = Customer::create([
            'name' => 'Member', 'no_telp' => '0800000003', 'address' => 'Jl. Test',
            'is_loyalty_member' => true, 'member_code' => 'MEM-'.uniqid(),
            'loyalty_tier' => 'regular', 'loyalty_points' => 0,
        ]);
        $voucher = CustomerVoucher::create([
            'customer_id' => $customer->id,
            'code' => 'VCR-'.uniqid(), 'name' => 'Voucher 10rb',
            'discount_type' => CustomerVoucher::TYPE_FIXED_AMOUNT,
            'discount_value' => 10000, 'minimum_order' => 0,
            'is_active' => true, 'is_used' => false,
        ]);
        $reducing = $this->makeField([
            'name' => 'Potongan 10%', 'type' => 'subtract',
            'value_mode' => 'percent', 'sort_order' => 10,
        ]);
        $additive = $this->makeField([
            'name' => 'Biaya Layanan', 'type' => 'add',
            'value_mode' => 'both', 'sort_order' => 11,
        ]);

        // Subtotal 100000 - voucher 10000 = 90000
        // - custom reducing 10% of 90000 = 9000 -> 81000
        // + custom additive 5% of 81000 = 4050 -> 85050
        $transaction = $this->checkout([
            ['id' => $additive->id, 'mode' => 'percent', 'value' => 5],
            ['id' => $reducing->id, 'mode' => 'percent', 'value' => 10],
        ], ['customer' => $customer, 'voucher' => $voucher]);

        $this->assertSame(85050, $transaction->fresh()->grand_total);
        $this->assertSame(9000, $transaction->fresh()->custom_reducing_total);
        $this->assertSame(4050, $transaction->fresh()->custom_additive_total);
        // Kolom legacy tidak dobel: discount/tax_total tetap manual/PPN otomatis.
        $this->assertSame(0, (int) $transaction->fresh()->discount);
        $this->assertSame(0, (int) $transaction->fresh()->tax_total);

        // Snapshot follows admin sort order, not payload order.
        $adjustments = $transaction->adjustments()->get();
        $this->assertSame(['Potongan 10%', 'Biaya Layanan'], $adjustments->pluck('field_name')->all());
        $this->assertSame([9000, 4050], $adjustments->pluck('amount')->all());
        $this->assertSame(['percent', 'percent'], $adjustments->pluck('value_mode')->all());
    }

    public function test_snapshot_survives_rename_hide_and_delete(): void
    {
        $field = $this->makeField(['name' => 'Biaya Admin', 'type' => 'add']);
        $transaction = $this->checkout([
            ['id' => $field->id, 'mode' => 'nominal', 'value' => 2500],
        ]);
        $this->assertSame(102500, $transaction->fresh()->grand_total);

        $field->update(['name' => 'Nama Baru', 'is_visible' => false]);
        $snapshot = $transaction->adjustments()->first();
        $this->assertSame('Biaya Admin', $snapshot->field_name);
        $this->assertSame(2500, $snapshot->amount);

        $field->delete();
        $snapshot = $transaction->adjustments()->first();
        $this->assertNotNull($snapshot);
        $this->assertNull($snapshot->transaction_field_id);
        $this->assertSame('Biaya Admin', $snapshot->field_name);
    }

    public function test_server_rejects_hidden_unknown_and_disallowed_mode(): void
    {
        $hidden = $this->makeField(['name' => 'Sembunyi', 'is_visible' => false]);
        $nominalOnly = $this->makeField([
            'name' => 'Rp Saja', 'value_mode' => 'nominal', 'sort_order' => 11,
        ]);

        foreach ([
            [['id' => $hidden->id, 'mode' => 'nominal', 'value' => 1000]],
            [['id' => 999999, 'mode' => 'nominal', 'value' => 1000]],
            [['id' => $nominalOnly->id, 'mode' => 'percent', 'value' => 10]],
            [
                ['id' => $nominalOnly->id, 'mode' => 'nominal', 'value' => 1000],
                ['id' => $nominalOnly->id, 'mode' => 'nominal', 'value' => 1000],
            ],
        ] as $fields) {
            try {
                $this->checkout($fields);
                $this->fail('Expected ValidationException for '.json_encode($fields));
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
            Cart::query()->delete();
        }
    }

    public function test_nominal_reducing_capped_at_remaining_total(): void
    {
        $field = $this->makeField(['name' => 'Potongan Besar', 'type' => 'subtract']);
        $transaction = $this->checkout([
            ['id' => $field->id, 'mode' => 'nominal', 'value' => 999999],
        ]);

        $this->assertSame(0, $transaction->fresh()->grand_total);
        $this->assertSame(100000, $transaction->fresh()->custom_reducing_total);
    }

    public function test_qris_nominal_follows_final_grand_total(): void
    {
        PaymentSetting::create([
            'default_gateway' => 'qris',
            'qris_enabled' => true,
            'qris_string' => self::STATIC_QRIS,
        ]);
        Cart::create([
            'cashier_id' => $this->cashier->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'conversion_factor' => 1,
            'qty' => 1,
            'price' => 100000,
        ]);

        $diskon = TransactionField::where('legacy_key', 'discount')->first();
        $pajak = TransactionField::where('legacy_key', 'tax')->first();

        // 100000 - Diskon 10% = 90000 + Pajak Rp5000 = 95000.
        $this->actingAs($this->cashier)->post(route('transactions.store'), [
            'discount' => 0,
            'cash' => 0,
            'payment_gateway' => 'qris',
            'fields' => [
                ['id' => $diskon->id, 'mode' => 'percent', 'value' => 10],
                ['id' => $pajak->id, 'mode' => 'nominal', 'value' => 5000],
            ],
        ])->assertRedirect();

        $transaction = Transaction::latest('id')->first();
        $this->assertSame(95000, $transaction->grand_total);
        $this->assertStringContainsString('5405950005802ID', $transaction->qr_string);
        $this->assertSame(
            ['Diskon', 'Pajak'],
            $transaction->adjustments()->pluck('field_name')->all()
        );
    }

    public function test_pay_later_and_split_tender_use_final_total(): void
    {
        $customer = Customer::create([
            'name' => 'Piutang', 'no_telp' => '0800000004', 'address' => 'Jl. Test',
        ]);
        $fee = $this->makeField(['name' => 'Biaya Kirim Custom', 'type' => 'add']);

        $payLater = $this->checkout(
            [['id' => $fee->id, 'mode' => 'nominal', 'value' => 7000]],
            [
                'customer' => $customer,
                'isPayLater' => true,
                'dueDate' => now()->addDays(7)->toDateString(),
                'isCashPayment' => false,
            ]
        );
        $this->assertSame(107000, $payLater->fresh()->grand_total);
        $this->assertSame(107000, (int) Receivable::where('transaction_id', $payLater->id)->value('total'));

        $bankAccount = BankAccount::create([
            'bank_name' => 'BCA', 'account_number' => '1234567890',
            'account_name' => 'Toko Test', 'is_active' => true, 'sort_order' => 0,
        ]);
        $split = $this->checkout(
            [['id' => $fee->id, 'mode' => 'nominal', 'value' => 7000]],
            [
                'isCashPayment' => false,
                'useTenders' => true,
                'tenderInput' => [
                    ['method' => 'cash', 'amount' => 50000, 'cash_received' => 50000],
                    ['method' => 'bank_transfer', 'amount' => 57000, 'bank_account_id' => $bankAccount->id],
                ],
            ]
        );
        $this->assertSame(107000, $split->fresh()->grand_total);
        $this->assertSame(107000, (int) $split->tenders()->sum('amount'));
    }

    public function test_dine_in_settlement_applies_custom_fields(): void
    {
        $area = DineArea::create(['name' => 'Indoor', 'is_active' => true]);
        $table = DiningTable::create([
            'dine_area_id' => $area->id, 'name' => 'Meja Kolom',
            'is_active' => true, 'capacity' => 4,
        ]);
        $session = app(DineSessionService::class)->open($table, 2, null, $this->cashier->id);
        $bill = DineBill::create([
            'dine_session_id' => $session->id, 'sequence' => 1,
            'status' => DineBill::STATUS_OPEN,
            'subtotal' => 100000, 'grand_total' => 100000,
        ]);
        $order = DineOrder::create([
            'dine_table_id' => $table->id,
            'dine_session_id' => $session->id,
            'access_token' => 'kolom-'.uniqid(),
            'status' => DineOrder::STATUS_ACCEPTED,
            'source' => DineOrder::SOURCE_QR,
            'subtotal' => 100000,
        ]);
        $order->items()->create([
            'dine_bill_id' => $bill->id,
            'product_id' => $this->product->id,
            'qty' => 1,
            'price' => 100000,
            'unit_cost' => 5000,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
        ]);

        $diskon = TransactionField::where('legacy_key', 'discount')->first();
        $result = app(DineBillSettlementService::class)->settle($bill, new DineSettlementContext(
            userId: $this->cashier->id,
            isCashPayment: true,
            cashAmount: 100000,
            fields: [['id' => $diskon->id, 'mode' => 'percent', 'value' => 10]],
        ));

        $this->assertSame(90000, $result->grandTotal);
        $this->assertSame(10000, $result->transaction->custom_reducing_total);
        $this->assertSame(
            ['Diskon'],
            $result->transaction->adjustments()->pluck('field_name')->all()
        );
    }
}
