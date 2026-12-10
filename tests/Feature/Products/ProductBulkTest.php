<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductBulkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Category $category;

    private Category $otherCategory;

    private Warehouse $warehouse;

    private Unit $pcs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);

        $this->category = Category::create(['name' => 'Ayam', 'image' => 'categories/a.jpg', 'description' => 'test']);
        $this->otherCategory = Category::create(['name' => 'Minuman', 'image' => 'categories/b.jpg', 'description' => 'test']);
        $this->warehouse = Warehouse::create([
            'code' => 'PUSAT', 'name' => 'Gudang Pusat', 'type' => 'main',
            'is_active' => true, 'sort_order' => 0,
        ]);
        $this->pcs = Unit::firstOrCreate(['code' => 'PCS'], ['code' => 'PCS', 'name' => 'Pieces', 'symbol' => 'pcs']);

        Storage::fake('local');
    }

    private function makeProduct(array $overrides = []): Product
    {
        static $seq = 0;
        $seq++;

        return Product::create(array_merge([
            'image' => "bulk-{$seq}.jpg",
            'barcode' => "BC-BULK-{$seq}",
            'sku' => "SKU-BULK-{$seq}",
            'title' => "Produk Bulk {$seq}",
            'description' => 'test',
            'category_id' => $this->category->id,
            'buy_price' => 5000,
            'sell_price' => 9000,
            'stock' => 10,
            'tax_rate' => 0,
            'tax_type' => 'exclusive',
        ], $overrides));
    }

    private function bulkRow(array $overrides = []): array
    {
        static $seq = 0;
        $seq++;

        return array_merge([
            'title' => "Produk Massal {$seq}",
            'sku' => "SKU-MASSAL-{$seq}",
            'barcode' => null,
            'category_id' => $this->category->id,
            'buy_price' => 5000,
            'sell_price' => 9000,
            'stock' => 7,
            'track_stock' => true,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'unit_id' => $this->pcs->id,
            'conversion_factor' => 1,
        ], $overrides);
    }

    public function test_index_filters_products_by_category_and_search(): void
    {
        $this->makeProduct(['title' => 'Ayam Crispy']);
        $this->makeProduct(['title' => 'Es Teh', 'category_id' => $this->otherCategory->id]);

        $this->get(route('products.index', ['category_id' => $this->otherCategory->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.title', 'Es Teh')
                ->where('filters.category_id', (string) $this->otherCategory->id)
                ->has('categories', 2));

        $this->get(route('products.index', ['category_id' => $this->category->id, 'search' => 'Es']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
    }

    public function test_bulk_store_creates_all_rows_with_stock_and_units(): void
    {
        $response = $this->post(route('products.bulk-store'), [
            'products' => [
                $this->bulkRow(['title' => 'Massal Satu', 'stock' => 7]),
                $this->bulkRow(['title' => 'Massal Dua', 'category_id' => $this->otherCategory->id, 'barcode' => 'BC-DUA']),
                $this->bulkRow(['title' => 'Massal Tiga', 'unit_id' => null, 'conversion_factor' => null]),
            ],
        ]);

        $response->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Berhasil menambahkan 3 produk.');

        $this->assertDatabaseCount('products', 3);
        $one = Product::where('title', 'Massal Satu')->first();
        $this->assertSame(7, $one->stock);
        $this->assertDatabaseHas('product_warehouse', [
            'product_id' => $one->id, 'warehouse_id' => $this->warehouse->id, 'stock' => 7,
        ]);
        $this->assertDatabaseHas('product_units', [
            'product_id' => $one->id, 'unit_id' => $this->pcs->id, 'is_base' => true,
        ]);
    }

    public function test_bulk_store_invalid_row_saves_nothing_and_marks_the_row(): void
    {
        $existing = $this->makeProduct();

        $response = $this->from(route('products.bulk-create'))->post(route('products.bulk-store'), [
            'products' => [
                $this->bulkRow(['title' => 'Baris Bagus']),
                $this->bulkRow(['title' => '', 'sku' => $existing->sku]),
            ],
        ]);

        $response->assertRedirect(route('products.bulk-create'))
            ->assertSessionHasErrors(['products.1.title', 'products.1.sku']);

        // Semua-atau-tidak: baris bagus pun tidak tersimpan.
        $this->assertDatabaseMissing('products', ['title' => 'Baris Bagus']);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_bulk_edit_page_lists_only_selected_and_update_saves_changes(): void
    {
        $a = $this->makeProduct(['title' => 'Edit A']);
        $b = $this->makeProduct(['title' => 'Edit B', 'category_id' => $this->otherCategory->id]);
        $karton = Unit::firstOrCreate(['code' => 'KARTON'], ['code' => 'KARTON', 'name' => 'Karton', 'symbol' => 'krt']);
        $a->units()->attach($this->pcs->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => 5000, 'sell_price' => 9000]);

        // Hanya produk terpilih yang dimuat, urutan mengikuti pilihan.
        $this->get(route('products.bulk-edit', ['ids' => [$b->id, $a->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Products/BulkEdit')
                ->has('products', 2)
                ->where('products.0.id', $b->id)
                ->where('products.1.id', $a->id)
                ->where('selectedIds', [$b->id, $a->id]));

        $row = fn (Product $p, array $overrides = []) => array_merge([
            'id' => $p->id,
            'title' => $p->title,
            'sku' => $p->sku,
            'barcode' => $p->barcode,
            'category_id' => $p->category_id,
            'buy_price' => $p->buy_price,
            'sell_price' => $p->sell_price,
            'track_stock' => true,
            'tax_type' => 'exclusive',
            'tax_rate' => 0,
            'unit_id' => $this->pcs->id,
            'conversion_factor' => 1,
        ], $overrides);

        $this->from(route('products.bulk-edit'))->put(route('products.bulk-update'), [
            'products' => [
                $row($a, ['title' => 'Edit A Baru', 'sell_price' => 12000, 'unit_id' => $karton->id, 'conversion_factor' => 10]),
                $row($b, ['category_id' => $this->category->id, 'buy_price' => 6000]),
            ],
        ])->assertRedirect(route('products.bulk-edit'))
            ->assertSessionHas('success', 'Berhasil memperbarui 2 produk.');

        $this->assertDatabaseHas('products', ['id' => $a->id, 'title' => 'Edit A Baru', 'sell_price' => 12000]);
        $this->assertDatabaseHas('products', ['id' => $b->id, 'category_id' => $this->category->id, 'buy_price' => 6000]);
        $this->assertDatabaseHas('product_units', [
            'product_id' => $a->id, 'unit_id' => $karton->id, 'is_base' => true, 'conversion_factor' => 10,
        ]);
        // Satuan utama diganti, bukan ditambah: PCS lama tidak tertinggal
        // sebagai satuan tambahan.
        $this->assertDatabaseMissing('product_units', [
            'product_id' => $a->id, 'unit_id' => $this->pcs->id,
        ]);
        $this->assertSame(1, $a->units()->count());
    }

    public function test_bulk_update_changing_base_unit_replaces_it_without_stacking(): void
    {
        $box = Unit::firstOrCreate(['code' => 'BOX'], ['code' => 'BOX', 'name' => 'Box', 'symbol' => 'box']);
        $dus = Unit::firstOrCreate(['code' => 'DUS'], ['code' => 'DUS', 'name' => 'Dus', 'symbol' => 'dus']);

        $row = fn (Product $p, int $unitId, $conversion = 1) => [
            'id' => $p->id, 'title' => $p->title, 'sku' => $p->sku, 'barcode' => $p->barcode,
            'category_id' => $p->category_id, 'buy_price' => $p->buy_price,
            'sell_price' => $p->sell_price, 'track_stock' => true,
            'tax_type' => 'exclusive', 'tax_rate' => 0,
            'unit_id' => $unitId, 'conversion_factor' => $conversion,
        ];
        $bulkUpdate = fn (array $rows) => $this->from(route('products.bulk-edit'))
            ->put(route('products.bulk-update'), ['products' => $rows])
            ->assertRedirect(route('products.bulk-edit'))
            ->assertSessionHas('success');

        // Contoh Reza: BOX diubah jadi PCS, satuan tetap satu.
        $single = $this->makeProduct(['title' => 'Satu Satuan']);
        $single->units()->attach($box->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => 5000, 'sell_price' => 9000]);

        $bulkUpdate([$row($single, $this->pcs->id)]);

        $this->assertSame(1, $single->units()->count());
        $this->assertDatabaseHas('product_units', [
            'product_id' => $single->id, 'unit_id' => $this->pcs->id, 'is_base' => true, 'conversion_factor' => 1,
        ]);
        $this->assertDatabaseMissing('product_units', [
            'product_id' => $single->id, 'unit_id' => $box->id,
        ]);

        // Edit berulang tidak menumpuk satuan.
        $bulkUpdate([$row($single, $box->id)]);
        $bulkUpdate([$row($single, $this->pcs->id)]);
        $this->assertSame(1, $single->units()->count());
        $this->assertDatabaseHas('product_units', [
            'product_id' => $single->id, 'unit_id' => $this->pcs->id, 'is_base' => true,
        ]);

        // Satuan tambahan lain dipertahankan saat satuan utama diganti.
        $withExtra = $this->makeProduct(['title' => 'Ada Tambahan']);
        $withExtra->units()->attach($box->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => 5000, 'sell_price' => 9000]);
        $withExtra->units()->attach($dus->id, ['is_base' => false, 'conversion_factor' => 12, 'buy_price' => 60000, 'sell_price' => 100000]);

        $bulkUpdate([$row($withExtra, $this->pcs->id)]);

        $this->assertSame(2, $withExtra->units()->count());
        $this->assertDatabaseHas('product_units', [
            'product_id' => $withExtra->id, 'unit_id' => $this->pcs->id, 'is_base' => true,
        ]);
        $this->assertDatabaseHas('product_units', [
            'product_id' => $withExtra->id, 'unit_id' => $dus->id, 'is_base' => false, 'conversion_factor' => 12,
        ]);
        $this->assertDatabaseMissing('product_units', [
            'product_id' => $withExtra->id, 'unit_id' => $box->id,
        ]);

        // Satuan tujuan sudah jadi tambahan: naik jadi utama tanpa dobel,
        // konversinya mengikuti isian edit massal.
        $promote = $this->makeProduct(['title' => 'Naik Utama']);
        $promote->units()->attach($box->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => 5000, 'sell_price' => 9000]);
        $promote->units()->attach($this->pcs->id, ['is_base' => false, 'conversion_factor' => 1, 'buy_price' => 5000, 'sell_price' => 9000]);

        $bulkUpdate([$row($promote, $this->pcs->id, 2)]);

        $this->assertSame(2, $promote->units()->count());
        $this->assertSame(1, $promote->units()->where('units.id', $this->pcs->id)->count());
        $this->assertDatabaseHas('product_units', [
            'product_id' => $promote->id, 'unit_id' => $this->pcs->id, 'is_base' => true, 'conversion_factor' => 2,
        ]);
        $this->assertDatabaseHas('product_units', [
            'product_id' => $promote->id, 'unit_id' => $box->id, 'is_base' => false,
        ]);
    }

    public function test_bulk_edit_without_ids_loads_nothing_and_invalid_ids_are_ignored(): void
    {
        $a = $this->makeProduct(['title' => 'Terpilih A']);
        $this->makeProduct(['title' => 'Tidak Terpilih']);

        // Tanpa ids: halaman kosong, tidak memuat semua produk.
        $this->get(route('products.bulk-edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Products/BulkEdit')
                ->has('products', 0)
                ->where('selectedIds', []));

        // Id tidak valid, duplikat, dan bukan angka diabaikan tanpa 500;
        // hanya id valid yang dimuat sekali.
        $this->get(route('products.bulk-edit', ['ids' => [$a->id, $a->id, 999999, 'acak', 0, -1]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('products', 1)
                ->where('products.0.id', $a->id)
                ->where('selectedIds', [$a->id]));

        // Bentuk string koma juga diterima.
        $this->get(route('products.bulk-edit', ['ids' => (string) $a->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('products', 1));
    }

    public function test_bulk_update_invalid_row_saves_nothing(): void
    {
        $a = $this->makeProduct(['title' => 'Tetap A']);
        $b = $this->makeProduct(['title' => 'Tetap B']);

        $row = fn (Product $p, array $overrides = []) => array_merge([
            'id' => $p->id, 'title' => $p->title, 'sku' => $p->sku, 'barcode' => $p->barcode,
            'category_id' => $p->category_id, 'buy_price' => $p->buy_price,
            'sell_price' => $p->sell_price, 'track_stock' => true,
            'tax_type' => 'exclusive', 'tax_rate' => 0,
            'unit_id' => null, 'conversion_factor' => null,
        ], $overrides);

        $this->from(route('products.bulk-edit'))->put(route('products.bulk-update'), [
            'products' => [
                $row($a, ['title' => 'Berubah A']),
                $row($b, ['sku' => $a->sku]),
            ],
        ])->assertSessionHasErrors(['products.1.sku']);

        $this->assertDatabaseHas('products', ['id' => $a->id, 'title' => 'Tetap A']);
    }

    public function test_bulk_destroy_mixed_results_with_summary_and_images(): void
    {
        $free = $this->makeProduct(['title' => 'Bebas Hapus']);
        $sold = $this->makeProduct(['title' => 'Sudah Terjual']);
        $freeImage = basename($free->image);
        $soldImage = basename($sold->image);
        Storage::disk('local')->put('public/products/'.$freeImage, 'gambar');
        Storage::disk('local')->put('public/products/'.$soldImage, 'gambar');

        $transaction = Transaction::create([
            'cashier_id' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice' => 'TRX-BULK-DELETE',
            'cash' => 9000, 'change' => 0, 'discount' => 0, 'grand_total' => 9000,
            'payment_method' => 'cash', 'payment_status' => 'paid',
        ]);
        TransactionDetail::create([
            'transaction_id' => $transaction->id,
            'product_id' => $sold->id,
            'qty' => 1, 'price' => 9000,
        ]);

        $response = $this->from(route('products.index'))
            ->delete(route('products.bulk-destroy'), ['ids' => [$free->id, $sold->id]]);

        $response->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Berhasil menghapus 1 produk: Bebas Hapus.')
            ->assertSessionHas('error', 'Tidak berhasil menghapus 1 produk: Sudah Terjual — Produk tidak dapat dihapus karena sudah digunakan dalam transaksi.');

        $this->assertDatabaseMissing('products', ['id' => $free->id]);
        $this->assertDatabaseHas('products', ['id' => $sold->id]);
        Storage::disk('local')->assertMissing('public/products/'.$freeImage);
        Storage::disk('local')->assertExists('public/products/'.$soldImage);
    }

    public function test_cashier_cannot_use_bulk_product_features(): void
    {
        $cashier = User::where('email', 'cashier@gmail.com')->first();
        $cashier->markEmailAsVerified();
        $product = $this->makeProduct();

        $this->actingAs($cashier);
        $this->get(route('products.bulk-create'))->assertForbidden();
        $this->post(route('products.bulk-store'), ['products' => [$this->bulkRow()]])->assertForbidden();
        $this->get(route('products.bulk-edit'))->assertForbidden();
        $this->put(route('products.bulk-update'), ['products' => []])->assertForbidden();
        $this->delete(route('products.bulk-destroy'), ['ids' => [$product->id]])->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_index_sort_orders(): void
    {
        // Profit: Bravo 7000, Alpha 4000, Charlie 1000.
        $this->makeProduct(['title' => 'Alpha', 'buy_price' => 5000, 'sell_price' => 9000, 'stock' => 5]);
        $this->makeProduct(['title' => 'Bravo', 'buy_price' => 5000, 'sell_price' => 12000, 'stock' => 20]);
        $this->makeProduct(['title' => 'Charlie', 'buy_price' => 8000, 'sell_price' => 9000, 'stock' => 1, 'category_id' => $this->otherCategory->id]);

        $expected = [
            'profit_desc' => ['Bravo', 'Alpha', 'Charlie'],
            'profit_asc' => ['Charlie', 'Alpha', 'Bravo'],
            'price_desc' => ['Bravo', 'Alpha', 'Charlie'],
            'price_asc' => ['Alpha', 'Charlie', 'Bravo'],
            'name_asc' => ['Alpha', 'Bravo', 'Charlie'],
            'name_desc' => ['Charlie', 'Bravo', 'Alpha'],
            'stock_desc' => ['Bravo', 'Alpha', 'Charlie'],
            'stock_asc' => ['Charlie', 'Alpha', 'Bravo'],
        ];

        foreach ($expected as $sort => $titles) {
            $this->get(route('products.index', ['sort' => $sort]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('filters.sort', $sort)
                    ->where('products.data', fn ($data) => collect($data)->pluck('title')->all() === $titles));

        }

        // Sortir digabung filter kategori: hanya kategori Ayam, profit tertinggi dulu.
        $this->get(route('products.index', ['category_id' => $this->category->id, 'sort' => 'profit_desc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data', fn ($data) => collect($data)->pluck('title')->all() === ['Bravo', 'Alpha']));

        // Sortir tidak dikenal jatuh ke bawaan, bukan error.
        $this->get(route('products.index', ['sort' => 'acak']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.sort', ''));
    }

    public function test_stock_sort_untracked_and_composite_are_unlimited(): void
    {
        $tracked = $this->makeProduct(['title' => 'Terlacak', 'stock' => 3]);
        $this->makeProduct(['title' => 'Bebas Stok', 'stock' => 0, 'track_stock' => false]);

        $component = $this->makeProduct(['title' => 'Komponen', 'stock' => 11]);
        $composite = $this->makeProduct(['title' => 'Paket Komposit', 'stock' => 0, 'is_composite' => true]);
        $composite->components()->attach($component->id, ['qty' => 2]);

        // Stok efektif: Bebas Stok tak terbatas, Komponen 11,
        // Paket Komposit floor(11/2)=5, Terlacak 3.
        $this->get(route('products.index', ['sort' => 'stock_desc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data', fn ($data) => collect($data)->pluck('title')->all()
                    === ['Bebas Stok', 'Komponen', 'Paket Komposit', 'Terlacak']));

        $this->get(route('products.index', ['sort' => 'stock_asc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data', fn ($data) => collect($data)->pluck('title')->all()
                    === ['Terlacak', 'Paket Komposit', 'Komponen', 'Bebas Stok']));

        // Gabungan filter kategori + sortir stok.
        $this->get(route('products.index', ['category_id' => $this->otherCategory->id, 'sort' => 'stock_desc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
        $this->assertNotNull($tracked);
    }
}
