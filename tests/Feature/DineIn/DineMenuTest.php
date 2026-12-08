<?php

namespace Tests\Feature\DineIn;

use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Product;
use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DineMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
    }

    private function createCategoryWithProduct(): Product
    {
        $category = Category::create([
            'name' => 'Makanan',
            'image' => 'categories/test.jpg',
            'description' => 'Kategori untuk test',
        ]);

        $product = Product::create([
            'title' => 'Ayam Crispy Original',
            'sku' => 'SKU-DINE-MENU',
            'buy_price' => 5000,
            'sell_price' => 9000,
            'stock' => 10,
            'image' => 'products/test.jpg',
            'barcode' => 'BC-DINE-MENU',
            'description' => 'Deskripsi produk test',
            'tax_rate' => 0,
            'category_id' => $category->id,
            'track_stock' => false,
        ]);

        // Produk produksi Reza punya unit (mis. KARTON); menu tamu harus
        // tetap terbuka untuk produk ber-unit.
        $unit = Unit::firstOrCreate(
            ['code' => 'KARTON'],
            ['name' => 'Karton', 'symbol' => 'ktn']
        );
        $product->units()->attach($unit->id, [
            'is_base' => true,
            'conversion_factor' => 1,
            'buy_price' => 5000,
            'sell_price' => 9000,
        ]);

        return $product;
    }

    public function test_guest_opens_table_menu_from_qr_token(): void
    {
        $product = $this->createCategoryWithProduct();
        $table = DiningTable::create([
            'name' => 'SMB-002',
            'is_active' => true,
            'capacity' => 4,
            'sort_order' => 0,
        ]);

        // Tamu hasil scan QR: tanpa login, meja tanpa area.
        $this->get('/dine/'.$table->token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/DineMenu')
                ->where('table.name', 'SMB-002')
                ->has('categories', 1)
                ->where('categories.0.name', 'Makanan')
                ->has('products', 1)
                ->where('products.0.id', $product->id)
                ->where('products.0.title', 'Ayam Crispy Original')
            );
    }

    public function test_unknown_table_token_is_404(): void
    {
        $this->get('/dine/8b5fedde-aadf-4e2d-8d0e-9a8c716a8ade')->assertNotFound();
    }

    public function test_inactive_table_is_404(): void
    {
        $table = DiningTable::create([
            'name' => 'Meja Nonaktif',
            'is_active' => false,
            'capacity' => 4,
            'sort_order' => 0,
        ]);

        $this->get('/dine/'.$table->token)->assertNotFound();
    }
}
