<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Category;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\ModifierService;
use App\Services\OutletAccessService;
use App\Services\StockMutationService;
use App\Services\TaxService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProductController extends Controller
{
    public function __construct(
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService,
        private readonly ModifierService $modifierService,
        private readonly TaxService $taxService,
    ) {}

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        $products = Product::when($request->search, function ($products, $search) {
            $products = $products->where('title', 'like', '%'.$search.'%');
        })->with('category')->latest()->paginate($this->perPage())->withQueryString();

        $warehouses = $this->outletAccessService->warehousesFor($request->user());

        return Inertia::render('Dashboard/Products/Index', [
            'products' => $products,
            'warehouses' => $warehouses,
            // Flash harus sampai ke halaman: penolakan hapus berbentuk
            // redirect back + flash error, yang bagi Inertia adalah
            // kunjungan sukses. Tanpa prop ini toast sukses hardcoded
            // di frontend menyesatkan (pola sama seperti dine-tables).
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create(Request $request)
    {
        // get categories
        $categories = Category::all();

        // get non-composite products for composite component selection
        $products = Product::where('is_composite', false)
            ->orderBy('title')
            ->get(['id', 'title', 'sell_price', 'is_composite']);

        // return inertia
        return Inertia::render('Dashboard/Products/Create', [
            // Tarif PPN awal produk baru mengikuti Pengaturan Toko;
            // tetap bisa diubah per produk di form sebelum simpan.
            'defaultTaxRate' => $this->taxService->getDefaultRate(
                $this->outletAccessService->activeOutlet($request)
            ),
            'categories' => $categories,
            'products' => $products,
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'modifierGroups' => ModifierGroup::with('modifiers')->orderBy('name')->get(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return Response
     */
    public function store(StoreProductRequest $request)
    {
        if ($request->boolean('is_composite')) {
            $this->validateComponentProducts($request);
        }

        // upload image
        $image = $request->file('image');
        $image?->storeAs('public/products', $image->hashName());

        // create product
        $product = Product::create([
            'image' => $image?->hashName(),
            'barcode' => $request->barcode,
            'sku' => $request->sku,
            'title' => $request->title,
            'description' => $request->description,
            'category_id' => $request->category_id,
            'buy_price' => $request->buy_price,
            // Komposit: harga diisi dari komponen setelah sync (lihat
            // syncComponents), stok sendiri selalu 0.
            'sell_price' => $request->boolean('is_composite') ? 0 : $request->sell_price,
            'stock' => $request->boolean('is_composite') ? 0 : $request->stock,
            'min_stock' => $request->min_stock ?? 0,
            'max_stock' => $request->max_stock ?? 0,
            'tax_type' => $request->input('tax_type', 'exclusive'),
            'tax_rate' => $request->input('tax_rate', $this->taxService->getDefaultRate($this->outletAccessService->activeOutlet($request))),
            'is_composite' => $request->boolean('is_composite'),
            'track_stock' => $request->boolean('track_stock', true),
        ]);

        if ($request->boolean('is_composite')) {
            $this->syncComponents($product, $request->input('components'));
        } else {
            $this->syncUnits($product, $request->input('units'));

            // ponytail: keep global products.stock and per-warehouse pivot in sync; PUSAT (first active main) is the default warehouse
            $warehouse = Warehouse::find($request->warehouse_id)
                ?? Warehouse::active()->where('type', 'main')->orderBy('sort_order')->orderBy('code')->first()
                ?? Warehouse::active()->orderBy('sort_order')->orderBy('code')->first();

            abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 403);

            if ($warehouse) {
                ProductWarehouse::updateOrCreate(
                    ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
                    ['stock' => (int) $request->stock]
                );
            }

            $this->stockMutationService->recordInitialStock($product, $request->user()?->id, $warehouse?->id);
        }

        $this->syncModifiers($request, $product);

        $this->auditLogService->log(
            event: 'product.created',
            module: 'products',
            auditable: $product,
            description: 'Produk baru dibuat.',
            after: $this->productAuditPayload($product->fresh())
        );

        // redirect
        return to_route('products.index');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit(Product $product)
    {
        // get categories
        $categories = Category::all();

        // get non-composite products for composite component selection
        $products = Product::where('is_composite', false)
            ->where('id', '!=', $product->id)
            ->orderBy('title')
            ->get(['id', 'title', 'sell_price', 'is_composite']);

        return Inertia::render('Dashboard/Products/Edit', [
            'product' => $product->load('components', 'units'),
            'categories' => $categories,
            'products' => $products,
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'modifierGroups' => ModifierGroup::with('modifiers')->orderBy('name')->get(),
            'productModifierGroups' => $product->modifierGroups()->pluck('modifier_groups.id'),
            'productModifierOverrides' => $product->modifierOverrides()->pluck('price_delta', 'modifier_id'),
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function update(UpdateProductRequest $request, Product $product)
    {
        $before = $this->productAuditPayload($product);

        if ($request->boolean('is_composite')) {
            $this->validateComponentProducts($request, $product);
        } elseif ($product->is_composite && $product->components()->exists()) {
            return back()->withErrors([
                'components' => 'Produk komposit harus memiliki minimal satu komponen.',
            ]);
        }

        // check image update
        if ($request->file('image')) {

            // remove old image
            Storage::disk('local')->delete('public/products/'.basename($product->image));

            // upload new image
            $image = $request->file('image');
            $image->storeAs('public/products', $image->hashName());

            // update product with new image
            $product->update([
                'image' => $image->hashName(),
                'barcode' => $request->barcode,
                'sku' => $request->sku,
                'title' => $request->title,
                'description' => $request->description,
                'category_id' => $request->category_id,
                'buy_price' => $request->buy_price,
                'sell_price' => $request->sell_price,
                'min_stock' => $request->min_stock ?? 0,
                'max_stock' => $request->max_stock ?? 0,
                'tax_type' => $request->input('tax_type', 'exclusive'),
                'tax_rate' => $request->input('tax_rate', 11.00),
                'is_composite' => $request->boolean('is_composite'),
                'track_stock' => $request->boolean('track_stock', true),
            ]);

            if ($request->boolean('is_composite')) {
                $this->syncComponents($product, $request->input('components'));
            } else {
                $this->syncUnits($product, $request->input('units'));
            }

            $this->syncModifiers($request, $product);

            $this->logProductUpdate($product, $before);

            return to_route('products.index');
        }

        // update product without image
        $product->update([
            'barcode' => $request->barcode,
            'sku' => $request->sku,
            'title' => $request->title,
            'description' => $request->description,
            'category_id' => $request->category_id,
            'buy_price' => $request->buy_price,
            'sell_price' => $request->sell_price,
            'min_stock' => $request->min_stock ?? 0,
            'max_stock' => $request->max_stock ?? 0,
            'tax_type' => $request->input('tax_type', 'exclusive'),
            'tax_rate' => $request->input('tax_rate', 11.00),
            'is_composite' => $request->boolean('is_composite'),
            'track_stock' => $request->boolean('track_stock', true),
        ]);

        if ($request->boolean('is_composite')) {
            $this->syncComponents($product, $request->input('components'));
        } else {
            $this->syncUnits($product, $request->input('units'));
        }

        $this->syncModifiers($request, $product);

        $this->logProductUpdate($product, $before);

        // redirect
        return to_route('products.index');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy($id)
    {
        // find by ID
        $product = Product::findOrFail($id);

        // Tolak sebelum menyentuh apa pun: produk yang sudah berelasi
        // (mis. ada di transaksi) tidak boleh terhapus, dan gambarnya
        // tidak boleh ikut hilang.
        if ($blocker = $product->deletionBlocker()) {
            return back()->with('error', $blocker);
        }

        $before = $this->productAuditPayload($product);
        $image = $product->image ? basename($product->image) : null;

        try {
            // Record dulu; gambar hanya dihapus setelah record benar-benar
            // terhapus, supaya kegagalan tidak menghilangkan gambar.
            $product->delete();
        } catch (QueryException) {
            return back()->with('error', 'Produk tidak dapat dihapus karena masih terhubung dengan data lain.');
        }

        if ($image) {
            Storage::disk('local')->delete('public/products/'.$image);
        }

        $this->auditLogService->log(
            event: 'product.deleted',
            module: 'products',
            auditable: $product,
            description: 'Produk dihapus.',
            before: $before
        );

        // redirect
        return back()->with('success', 'Data berhasil dihapus!');
    }

    private function validateComponentProducts(Request $request, ?Product $product = null): void
    {
        $componentIds = collect($request->input('components'))
            ->pluck('component_product_id')
            ->unique();

        if ($product && $componentIds->contains($product->id)) {
            abort(422, 'Produk tidak bisa menjadi komponen dirinya sendiri.');
        }

        $compositeCount = Product::whereIn('id', $componentIds)->where('is_composite', true)->count();

        if ($compositeCount > 0) {
            abort(422, 'Komponen tidak boleh produk komposit lain.');
        }
    }

    private function syncComponents(Product $product, ?array $components): void
    {
        $product->components()->sync(
            collect($components)->mapWithKeys(fn (array $c) => [
                $c['component_product_id'] => ['qty' => (int) $c['qty']],
            ])
        );

        // Harga jual komposit tersimpan = jumlah harga komponen, supaya
        // daftar produk/POS tidak menampilkan 0. POS tetap menghitung
        // ulang dari komponen agar mengikuti perubahan harga komponen.
        $product->load('components');
        $product->update(['sell_price' => $product->compositeSellPrice()]);
    }

    private function syncUnits(Product $product, ?array $units): void
    {
        $rows = collect($units ?? [])
            ->keyBy('unit_id')
            ->map(fn (array $u) => [
                'is_base' => $u['is_base'],
                'conversion_factor' => $u['conversion_factor'],
                'buy_price' => $u['buy_price'] ?? $product->buy_price,
                'sell_price' => $u['sell_price'] ?? $product->sell_price,
                'barcode' => $u['barcode'] ?? null,
            ]);

        if ($rows->isEmpty()) {
            // ponytail: no units sent — only seed default PCS base when product has none (matches docs/features/unit-conversion.md)
            if ($product->units()->exists()) {
                return;
            }

            $pcs = Unit::where('code', 'PCS')->first();
            if ($pcs) {
                $product->units()->attach($pcs->id, [
                    'is_base' => true,
                    'conversion_factor' => 1,
                    'buy_price' => $product->buy_price,
                    'sell_price' => $product->sell_price,
                ]);
            }

            return;
        }

        if (! $rows->contains(fn ($r) => $r['is_base'])) {
            // ponytail: no explicit base unit sent — treat first row as base with factor 1
            $first = $rows->keys()->first();
            $rows[$first] = ['is_base' => true, 'conversion_factor' => 1] + $rows[$first];
        }

        $product->units()->sync($rows->all());
    }

    private function logProductUpdate(Product $product, array $before): void
    {
        $after = $this->productAuditPayload($product->fresh());

        $this->auditLogService->log(
            event: 'product.updated',
            module: 'products',
            auditable: $product,
            description: 'Data produk diperbarui.',
            before: $before,
            after: $after
        );

        if (
            (int) $before['buy_price'] !== (int) $after['buy_price']
            || (int) $before['sell_price'] !== (int) $after['sell_price']
        ) {
            $this->auditLogService->log(
                event: 'product.price_updated',
                module: 'products',
                auditable: $product,
                description: 'Harga produk diperbarui.',
                before: [
                    'buy_price' => $before['buy_price'],
                    'sell_price' => $before['sell_price'],
                ],
                after: [
                    'buy_price' => $after['buy_price'],
                    'sell_price' => $after['sell_price'],
                ]
            );
        }
    }

    private function syncModifiers(Request $request, Product $product): void
    {
        if ($request->has('modifier_groups')) {
            $this->modifierService->syncProductGroups($product, $request->input('modifier_groups', []));
        }

        if ($request->has('modifier_overrides')) {
            $this->modifierService->syncOverrides($product, $request->input('modifier_overrides', []));
        }
    }

    private function productAuditPayload(Product $product): array
    {
        return $this->auditLogService->only($product->toArray(), [
            'title',
            'barcode',
            'sku',
            'buy_price',
            'sell_price',
            'stock',
            'category_id',
        ]);
    }
}
