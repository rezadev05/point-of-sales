<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Category $category;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);

        $this->category = Category::create([
            'name' => 'Kategori Test',
            'image' => 'categories/test.jpg',
            'description' => 'Kategori untuk test',
        ]);

        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        Storage::fake('local');
    }

    private function makeProduct(string $image): Product
    {
        Storage::disk('local')->put('public/products/'.$image, 'gambar-produk');

        return Product::create([
            'image' => $image,
            'barcode' => 'BC-'.$image,
            'sku' => 'SKU-'.$image,
            'title' => 'Produk '.$image,
            'description' => 'test',
            'category_id' => $this->category->id,
            'buy_price' => 5000,
            'sell_price' => 9000,
            'stock' => 10,
            'tax_rate' => 0,
            'tax_type' => 'exclusive',
        ]);
    }

    private function sellProduct(Product $product): void
    {
        $transaction = Transaction::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-DELETE-TEST',
            'cash' => 9000,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 9000,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        TransactionDetail::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'qty' => 1,
            'conversion_factor' => 1,
            'base_unit_price' => 9000,
            'unit_price' => 9000,
            'price' => 9000,
        ]);
    }

    public function test_web_delete_product_used_in_transaction_is_rejected_and_image_kept(): void
    {
        $product = $this->makeProduct('bertransaksi.jpg');
        $this->sellProduct($product);

        $this->from(route('products.index'))
            ->delete(route('products.destroy', $product->id))
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('error', 'Produk tidak dapat dihapus karena sudah digunakan dalam transaksi.')
            ->assertSessionMissing('success');

        $this->assertDatabaseHas('products', ['id' => $product->id]);
        Storage::disk('local')->assertExists('public/products/bertransaksi.jpg');
    }

    public function test_web_delete_free_product_removes_record_and_image(): void
    {
        $product = $this->makeProduct('bebas.jpg');

        $this->from(route('products.index'))
            ->delete(route('products.destroy', $product->id))
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Data berhasil dihapus!')
            ->assertSessionMissing('error');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        Storage::disk('local')->assertMissing('public/products/bebas.jpg');
    }

    public function test_api_delete_product_used_in_transaction_is_rejected_and_image_kept(): void
    {
        $product = $this->makeProduct('api-bertransaksi.jpg');
        $this->sellProduct($product);

        Sanctum::actingAs($this->admin, ['*']);

        $this->deleteJson("/api/v1/products/{$product->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Produk tidak dapat dihapus karena sudah digunakan dalam transaksi.');

        $this->assertDatabaseHas('products', ['id' => $product->id]);
        Storage::disk('local')->assertExists('public/products/api-bertransaksi.jpg');
    }

    public function test_api_delete_free_product_removes_record_and_image(): void
    {
        $product = $this->makeProduct('api-bebas.jpg');

        Sanctum::actingAs($this->admin, ['*']);

        $this->deleteJson("/api/v1/products/{$product->id}")->assertStatus(204);

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        Storage::disk('local')->assertMissing('public/products/api-bebas.jpg');
    }
}
