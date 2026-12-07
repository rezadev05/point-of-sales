<?php

namespace Tests\Feature\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProductsImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);

        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);
    }

    public function test_sample_file_imports_all_rows(): void
    {
        $file = $this->makeXlsx([
            ['Barcode', 'SKU', 'Nama', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok', 'Min Stok', 'Max Stok', 'Tipe Pajak', 'Tarif Pajak'],
            ['AYMCRONSI', 'AYMCRONSI', 'Ayam Crispy Original + Nasi', 'Ayam Crispy + Nasi', 10547.47, 14000, 10, null, null, 'exclusive', null],
            ['AYMCRSGPRKNS', 'AYMCRSGPRKNS', 'Ayam Crispy Geprek + Nasi', 'Ayam Crispy + Nasi', 11734.13, 17000, 10, null, null, 'exclusive', null],
        ]);

        $response = $this->post(route('import.products'), ['file' => $file]);

        $response->assertStatus(302);
        $response->assertSessionHas('success', 'Import selesai. 2 produk diimport.');
        $this->assertSame(2, Product::count());

        $product = Product::where('barcode', 'AYMCRONSI')->firstOrFail();
        $this->assertSame('Ayam Crispy Original + Nasi', $product->title);
        $this->assertSame(10547, $product->buy_price);
        $this->assertSame(14000, $product->sell_price);
        $this->assertSame(10, $product->stock);
        $this->assertSame('Ayam Crispy + Nasi', $product->category->name);
    }

    public function test_imported_stock_is_placed_in_main_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create([
            'code' => 'PUSAT',
            'name' => 'Pusat',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $file = $this->makeXlsx([
            ['Barcode', 'SKU', 'Nama', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok', 'Min Stok', 'Max Stok', 'Tipe Pajak', 'Tarif Pajak'],
            ['AYMCRONSI', 'AYMCRONSI', 'Ayam Crispy Original + Nasi', 'Ayam Crispy + Nasi', 10547, 14000, 10, null, null, 'exclusive', null],
        ]);

        $this->post(route('import.products'), ['file' => $file])->assertStatus(302);

        $product = Product::where('barcode', 'AYMCRONSI')->firstOrFail();
        $this->assertSame(10, (int) $product->warehouses()->where('warehouse_id', $warehouse->id)->first()?->pivot->stock);
    }

    public function test_import_with_invalid_row_returns_readable_error(): void
    {
        $file = $this->makeXlsx([
            ['Barcode', 'SKU', 'Nama', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok', 'Min Stok', 'Max Stok', 'Tipe Pajak', 'Tarif Pajak'],
            ['AYMCRONSI', 'AYMCRONSI', 'Ayam Crispy Original + Nasi', 'Ayam Crispy + Nasi', 10547, 14000, 10, null, null, 'exclusive', null],
            ['AYMCRSGPRKNS', 'AYMCRSGPRKNS', null, 'Ayam Crispy + Nasi', 11734, 17000, 10, null, null, 'exclusive', null],
        ]);

        $response = $this->post(route('import.products'), ['file' => $file]);

        $response->assertStatus(302);
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Baris 3', session('error'));
        $this->assertSame(0, Product::count());
    }

    public function test_reimport_updates_existing_product_instead_of_failing(): void
    {
        $rows = [
            ['Barcode', 'SKU', 'Nama', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok', 'Min Stok', 'Max Stok', 'Tipe Pajak', 'Tarif Pajak'],
            ['AYMCRONSI', 'AYMCRONSI', 'Ayam Crispy Original + Nasi', 'Ayam Crispy + Nasi', 10547, 14000, 10, null, null, 'exclusive', null],
        ];

        $this->post(route('import.products'), ['file' => $this->makeXlsx($rows)])->assertStatus(302);
        $this->post(route('import.products'), ['file' => $this->makeXlsx($rows)])->assertStatus(302);

        $this->assertSame(1, Product::count());
    }

    private function makeXlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');

        $path = tempnam(sys_get_temp_dir(), 'products-import-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'products.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
