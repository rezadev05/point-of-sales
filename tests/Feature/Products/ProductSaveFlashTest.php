<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Poin 1: simpan produk memberi info berhasil/gagal yang benar-benar
 * sampai ke halaman tujuan (flash sukses -> prop `flash` di daftar
 * produk untuk toast; gagal validasi -> error bag di form).
 */
class ProductSaveFlashTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $admin->markEmailAsVerified();
        $this->actingAs($admin);

        $this->category = Category::create([
            'name' => 'Kategori Test',
            'image' => 'categories/test.jpg',
            'description' => 'Kategori untuk test',
        ]);

        Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'barcode' => 'BRCD-FLASH-1',
            'sku' => 'SKU-FLASH-1',
            'title' => 'Ayam Crispy Original',
            'description' => 'Deskripsi uji.',
            'category_id' => $this->category->id,
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 10,
            'tax_rate' => 0,
        ], $overrides);
    }

    public function test_store_flashes_success_to_product_list(): void
    {
        $this->post(route('products.store'), $this->payload())
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Produk berhasil ditambahkan.');

        // Flash sampai ke halaman daftar sebagai prop untuk toast.
        $this->withSession(['success' => 'Produk berhasil ditambahkan.'])
            ->get(route('products.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard/Products/Index')
                ->where('flash.success', 'Produk berhasil ditambahkan.'));
    }

    public function test_update_flashes_success_to_product_list(): void
    {
        $product = Product::create([
            'image' => 'product.png',
            'barcode' => 'BRCD-FLASH-1',
            'sku' => 'SKU-FLASH-1',
            'title' => 'Ayam Crispy Original',
            'description' => 'Deskripsi uji.',
            'category_id' => $this->category->id,
            'buy_price' => 8000,
            'sell_price' => 13000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);

        $payload = $this->payload();
        unset($payload['stock']);

        $this->put(route('products.update', $product), $payload)
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Produk berhasil diperbarui.');
    }

    public function test_failed_save_returns_validation_errors_not_success(): void
    {
        $this->from(route('products.create'))
            ->post(route('products.store'), $this->payload(['title' => '']))
            ->assertRedirect(route('products.create'))
            ->assertSessionHasErrors(['title'])
            ->assertSessionMissing('success');
    }
}
