<?php

namespace Tests\Feature\Transactions;

use App\Enums\PaymentStatus;
use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Database\Seeders\CompositeExampleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BankCheckoutAndCompositePosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Outlet $outlet;

    private Warehouse $warehouse;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();

        $this->outlet = Outlet::create([
            'code' => 'OUT1',
            'name' => 'Outlet Satu',
            'is_active' => true,
            'is_sales_enabled' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);

        $this->category = Category::create([
            'name' => 'Uji',
            'description' => 'Kategori uji',
            'image' => 'category.png',
        ]);

        app(CashierShiftService::class)->openShift(
            $this->admin,
            $this->admin,
            100000,
            null,
            $this->warehouse->id
        );
    }

    private function makeProduct(string $title, int $sellPrice, int $stock, array $overrides = []): Product
    {
        $product = Product::create(array_merge([
            'category_id' => $this->category->id,
            'image' => 'product.png',
            'barcode' => 'BR-'.Str::upper(Str::random(10)),
            'sku' => 'SKU-'.Str::upper(Str::random(10)),
            'title' => $title,
            'description' => 'Produk uji.',
            'buy_price' => 1000,
            'sell_price' => $sellPrice,
            'stock' => $stock,
            'tax_rate' => 0,
        ], $overrides));

        if ($stock > 0) {
            $this->warehouse->products()->attach($product->id, ['stock' => $stock]);
        }

        return $product;
    }

    private function enableBankTransfer(): BankAccount
    {
        PaymentSetting::create([
            'default_gateway' => 'bank_transfer',
            'bank_transfer_enabled' => true,
        ]);

        // Rekening khusus outlet aktif (bukan global/outlet_id null):
        // tampil di POS, jadi checkout harus menerimanya.
        return BankAccount::create([
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko Uji',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $this->outlet->id,
        ]);
    }

    public function test_bank_transfer_checkout_with_outlet_account_is_saved(): void
    {
        $bankAccount = $this->enableBankTransfer();
        $product = $this->makeProduct('Produk Bank', 15000, 10);
        Cart::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id,
            'qty' => 2,
            'price' => 30000,
        ]);

        $response = $this->actingAs($this->admin)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'grand_total' => 30000,
                'cash' => 30000,
                'payment_gateway' => 'bank_transfer',
                'bank_account_id' => $bankAccount->id,
            ]);

        $transaction = Transaction::latest('id')->first();
        $this->assertNotNull($transaction, 'Transaksi bank harus tersimpan.');
        $response->assertRedirect(route('transactions.print', $transaction->invoice));
        $this->assertSame('bank_transfer', $transaction->payment_method);
        $this->assertSame($bankAccount->id, $transaction->bank_account_id);
        $this->assertSame(PaymentStatus::Pending, $transaction->payment_status);
        $this->assertSame(30000, (int) $transaction->grand_total);
        $this->assertDatabaseCount('carts', 0);
        $this->assertSame(8, $product->fresh()->stock);
        $this->assertSame(8, (int) $product->fresh()->warehouses()
            ->where('warehouse_id', $this->warehouse->id)->first()->pivot->stock);
    }

    public function test_bank_transfer_without_account_fails_and_keeps_cart(): void
    {
        $this->enableBankTransfer();
        $product = $this->makeProduct('Produk Bank', 15000, 10);
        Cart::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => 15000,
        ]);

        $this->actingAs($this->admin)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'grand_total' => 15000,
                'cash' => 15000,
                'payment_gateway' => 'bank_transfer',
                'bank_account_id' => null,
            ])
            ->assertRedirect(route('transactions.index'))
            ->assertSessionHasErrors('bank_account_id');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('carts', 1);
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_unconfigured_gateway_fails_and_keeps_cart(): void
    {
        $product = $this->makeProduct('Produk Bank', 15000, 10);
        Cart::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => 15000,
        ]);

        $this->actingAs($this->admin)
            ->from(route('transactions.index'))
            ->post(route('transactions.store'), [
                'grand_total' => 15000,
                'cash' => 15000,
                'payment_gateway' => 'bank_transfer',
                'bank_account_id' => 999,
            ])
            ->assertRedirect(route('transactions.index'))
            ->assertSessionHasErrors();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('carts', 1);
    }

    public function test_new_composite_has_component_price_and_is_addable_from_pos(): void
    {
        $componentA = $this->makeProduct('Komponen A', 6000, 10);
        $componentB = $this->makeProduct('Komponen B', 4000, 7);

        $this->actingAs($this->admin)
            ->post(route('products.store'), [
                'image' => UploadedFile::fake()->image('paket.png'),
                'barcode' => 'BR-PAKET-1',
                'sku' => 'SKU-PAKET-1',
                'title' => 'Paket Hemat',
                'description' => 'Paket uji.',
                'category_id' => $this->category->id,
                'buy_price' => 0,
                'sell_price' => 0,
                'stock' => 0,
                'is_composite' => '1',
                'track_stock' => '1',
                'tax_rate' => 0,
                'components' => [
                    ['component_product_id' => $componentA->id, 'qty' => 2],
                    ['component_product_id' => $componentB->id, 'qty' => 1],
                ],
            ])
            ->assertRedirect(route('products.index'));

        $composite = Product::where('title', 'Paket Hemat')->firstOrFail();
        // Harga jual tersimpan = jumlah harga komponen (2x6000 + 4000).
        $this->assertSame(16000, (int) $composite->sell_price);

        // Halaman transaksi: komposit tampil dengan harga & stok turunan
        // komponen di gudang shift (min(10/2, 7/1) = 5), bukan 0.
        $this->actingAs($this->admin)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($composite) {
                $products = collect($page->toArray()['props']['products']);
                $row = $products->firstWhere('id', $composite->id);

                $this->assertNotNull($row, 'Produk komposit harus tampil di POS.');
                $this->assertSame(16000, (int) $row['sell_price']);
                $this->assertSame(5, (int) $row['stock']);
            });

        // Masuk keranjang lalu ubah qty: stok dicek dari komponen.
        $this->actingAs($this->admin)
            ->post(route('transactions.addToCart'), [
                'product_id' => $composite->id,
                'qty' => 1,
            ])
            ->assertRedirect(route('transactions.index'));

        $cart = Cart::where('cashier_id', $this->admin->id)
            ->where('product_id', $composite->id)->firstOrFail();
        $this->assertSame(16000, (int) $cart->price);

        $this->actingAs($this->admin)
            ->patch(route('transactions.updateCart', $cart->id), ['qty' => 3])
            ->assertRedirect();

        $cart->refresh();
        $this->assertSame(3, (int) $cart->qty);
        $this->assertSame(48000, (int) $cart->price);

        // Qty melebihi stok komponen ditolak, keranjang tidak berubah.
        $this->actingAs($this->admin)
            ->patch(route('transactions.updateCart', $cart->id), ['qty' => 6])
            ->assertStatus(422);

        $this->assertSame(3, (int) $cart->fresh()->qty);
    }

    public function test_composite_checkout_decrements_components_in_sync(): void
    {
        $componentA = $this->makeProduct('Komponen A', 6000, 10);
        $componentB = $this->makeProduct('Komponen B', 4000, 7);
        $composite = $this->makeProduct('Paket Hemat', 0, 0, ['is_composite' => true]);
        $composite->components()->attach([
            $componentA->id => ['qty' => 2],
            $componentB->id => ['qty' => 1],
        ]);

        $this->actingAs($this->admin)
            ->post(route('transactions.addToCart'), [
                'product_id' => $composite->id,
                'qty' => 2,
            ])
            ->assertRedirect(route('transactions.index'));

        $this->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'grand_total' => 32000,
                'cash' => 32000,
            ])
            ->assertRedirect();

        $transaction = Transaction::latest('id')->firstOrFail();
        $this->assertSame(32000, (int) $transaction->grand_total);
        // Komponen A: 10 - 2*2 = 6; B: 7 - 2 = 5, pivot & global sinkron.
        $this->assertSame(6, $componentA->fresh()->stock);
        $this->assertSame(5, $componentB->fresh()->stock);
        $this->assertSame(6, (int) $componentA->fresh()->warehouses()
            ->where('warehouse_id', $this->warehouse->id)->first()->pivot->stock);
        $this->assertSame(5, (int) $componentB->fresh()->warehouses()
            ->where('warehouse_id', $this->warehouse->id)->first()->pivot->stock);
    }

    public function test_mixed_composite_stock_limited_only_by_tracked_components(): void
    {
        $tracked = $this->makeProduct('Komponen Terlacak', 6000, 6);
        $untracked = $this->makeProduct('Komponen Dapur', 4000, 0, ['track_stock' => false]);
        $composite = $this->makeProduct('Paket Campuran', 0, 0, ['is_composite' => true]);
        $composite->components()->attach([
            $tracked->id => ['qty' => 2],
            $untracked->id => ['qty' => 1],
        ]);

        // Stok paket = 6/2 = 3 dari komponen terlacak; komponen dapur
        // tanpa lacak stok (stok 0) tidak membuatnya Habis.
        $this->actingAs($this->admin)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($composite) {
                $row = collect($page->toArray()['props']['products'])
                    ->firstWhere('id', $composite->id);

                $this->assertNotNull($row, 'Paket campuran harus tampil di POS.');
                $this->assertSame(3, (int) $row['stock']);
                $this->assertTrue((bool) $row['track_stock']);
            });

        $this->actingAs($this->admin)
            ->post(route('transactions.addToCart'), [
                'product_id' => $composite->id,
                'qty' => 3,
            ])
            ->assertRedirect(route('transactions.index'));

        $cart = Cart::where('cashier_id', $this->admin->id)
            ->where('product_id', $composite->id)->firstOrFail();

        // Melebihi stok komponen terlacak tetap ditolak.
        $this->actingAs($this->admin)
            ->patch(route('transactions.updateCart', $cart->id), ['qty' => 4])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'grand_total' => 48000,
                'cash' => 48000,
            ])
            ->assertRedirect();

        // Terlacak berkurang pivot+global sinkron; tak terlacak tetap 0.
        $this->assertSame(0, $tracked->fresh()->stock);
        $this->assertSame(0, (int) $tracked->fresh()->warehouses()
            ->where('warehouse_id', $this->warehouse->id)->first()->pivot->stock);
        $this->assertSame(0, $untracked->fresh()->stock);
    }

    public function test_all_untracked_composite_is_unlimited_and_checkoutable(): void
    {
        $componentA = $this->makeProduct('Ayam Dapur', 13000, 0, ['track_stock' => false]);
        $componentB = $this->makeProduct('Es Teh Dapur', 3000, 0, ['track_stock' => false]);
        $composite = $this->makeProduct('Paket Dapur', 0, 0, ['is_composite' => true]);
        $composite->components()->attach([
            $componentA->id => ['qty' => 1],
            $componentB->id => ['qty' => 1],
        ]);

        // Semua komponen tanpa lacak stok: stok null (tak terbatas),
        // track_stock false, tidak berlabel Habis di POS.
        $this->actingAs($this->admin)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($composite) {
                $row = collect($page->toArray()['props']['products'])
                    ->firstWhere('id', $composite->id);

                $this->assertNotNull($row, 'Paket dapur harus tampil di POS.');
                $this->assertNull($row['stock']);
                $this->assertFalse((bool) $row['track_stock']);
                $this->assertSame(16000, (int) $row['sell_price']);
            });

        // Katalog API konsisten: stock null + track_stock false.
        Sanctum::actingAs($this->admin, ['*']);
        $response = $this->getJson('/api/v1/pos/products?search=Paket%20Dapur')->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $composite->id);
        $this->assertNotNull($row);
        $this->assertNull($row['stock']);
        $this->assertFalse($row['track_stock']);

        // Masuk keranjang qty besar lalu checkout: tidak ditolak stok.
        $this->actingAs($this->admin)
            ->post(route('transactions.addToCart'), [
                'product_id' => $composite->id,
                'qty' => 25,
            ])
            ->assertRedirect(route('transactions.index'));

        $cart = Cart::where('cashier_id', $this->admin->id)
            ->where('product_id', $composite->id)->firstOrFail();
        $this->assertSame(400000, (int) $cart->price);

        $this->actingAs($this->admin)
            ->patch(route('transactions.updateCart', $cart->id), ['qty' => 30])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('transactions.store'), [
                'grand_total' => 480000,
                'cash' => 480000,
            ])
            ->assertRedirect();

        $transaction = Transaction::latest('id')->firstOrFail();
        $this->assertSame(480000, (int) $transaction->grand_total);
        // Komponen tak terlacak tidak dipaksa negatif.
        $this->assertSame(0, $componentA->fresh()->stock);
        $this->assertSame(0, $componentB->fresh()->stock);
    }

    public function test_composite_example_seeder_is_idempotent_and_sellable(): void
    {
        $this->seed(CompositeExampleSeeder::class);
        $this->seed(CompositeExampleSeeder::class);

        $this->assertSame(1, Product::where('sku', 'CONTOH-AYAM-CRISPY')->count());
        $this->assertSame(1, Product::where('sku', 'CONTOH-ES-TEH')->count());
        $paket = Product::where('sku', 'CONTOH-PAKET-AYAM-ES-TEH')->sole();
        $this->assertSame(16000, $paket->compositeSellPrice());
        $this->assertNull($paket->compositeStock($this->warehouse->id));
        $this->assertFalse($paket->compositeTracksStock());

        $this->actingAs($this->admin)
            ->get(route('transactions.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($paket) {
                $row = collect($page->toArray()['props']['products'])
                    ->firstWhere('id', $paket->id);

                $this->assertNotNull($row, 'Contoh paket harus tampil di POS.');
                $this->assertSame('Contoh Paket Ayam + Es Teh', $row['title']);
                $this->assertSame(16000, (int) $row['sell_price']);
                $this->assertNull($row['stock']);
                $this->assertFalse((bool) $row['track_stock']);
            });

        $this->actingAs($this->admin)
            ->post(route('transactions.addToCart'), [
                'product_id' => $paket->id,
                'qty' => 1,
            ])
            ->assertRedirect(route('transactions.index'));

        $this->assertDatabaseHas('carts', [
            'product_id' => $paket->id,
            'qty' => 1,
            'price' => 16000,
        ]);
    }
}
