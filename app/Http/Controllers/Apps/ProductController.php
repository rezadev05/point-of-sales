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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
        })->when($request->filled('category_id'), function ($products) use ($request) {
            $products = $products->where('category_id', $request->integer('category_id'));
        })->with('category');
        $this->applyProductSort($products, $request->input('sort'));
        $products = $products->paginate($this->perPage())->withQueryString();

        $warehouses = $this->outletAccessService->warehousesFor($request->user());

        return Inertia::render('Dashboard/Products/Index', [
            'products' => $products,
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'filters' => [
                'search' => $request->input('search', ''),
                'category_id' => $request->input('category_id', ''),
                'sort' => $this->validProductSort($request->input('sort')),
            ],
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
     * Form tambah produk massal: baris produk bisa ditambah/dikurangi
     * tanpa batas di frontend, sekali simpan untuk semuanya.
     */
    public function bulkCreate(Request $request)
    {
        return Inertia::render('Dashboard/Products/BulkCreate', [
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'defaultTaxRate' => $this->taxService->getDefaultRate(
                $this->outletAccessService->activeOutlet($request)
            ),
        ]);
    }

    /**
     * Simpan produk massal, semua-atau-tidak: satu baris tidak valid
     * berarti tidak ada produk yang tersimpan, supaya tidak ada hasil
     * setengah jadi tanpa keterangan. Error ditandai per baris.
     */
    public function bulkStore(Request $request)
    {
        $rows = $this->normalizeBulkRows($request->input('products'));

        $validator = Validator::make(['products' => $rows], $this->bulkRowRules(), $this->bulkRowMessages());
        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        $warehouse = Warehouse::active()->where('type', 'main')->orderBy('sort_order')->orderBy('code')->first()
            ?? Warehouse::active()->orderBy('sort_order')->orderBy('code')->first();

        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 403);

        DB::transaction(function () use ($rows, $request, $warehouse) {
            foreach ($rows as $row) {
                $product = Product::create([
                    'image' => null,
                    'barcode' => $row['barcode'] ?? null,
                    'sku' => $row['sku'],
                    'title' => $row['title'],
                    'description' => null,
                    'category_id' => $row['category_id'],
                    'buy_price' => $row['buy_price'],
                    'sell_price' => $row['sell_price'],
                    'stock' => $row['stock'],
                    'min_stock' => 0,
                    'max_stock' => 0,
                    'tax_type' => $row['tax_type'] ?? 'exclusive',
                    'tax_rate' => $row['tax_rate'] ?? $this->taxService->getDefaultRate($this->outletAccessService->activeOutlet($request)),
                    'is_composite' => false,
                    'track_stock' => $row['track_stock'] ?? true,
                ]);

                $this->syncUnits($product, ! empty($row['unit_id']) ? [[
                    'unit_id' => $row['unit_id'],
                    'is_base' => true,
                    'conversion_factor' => $row['conversion_factor'] ?? 1,
                    'buy_price' => $row['buy_price'],
                    'sell_price' => $row['sell_price'],
                    'barcode' => $row['barcode'] ?? null,
                ]] : null);

                if ($warehouse) {
                    ProductWarehouse::updateOrCreate(
                        ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
                        ['stock' => (int) $row['stock']]
                    );
                }

                $this->stockMutationService->recordInitialStock($product, $request->user()?->id, $warehouse?->id);

                $this->auditLogService->log(
                    event: 'product.created',
                    module: 'products',
                    auditable: $product,
                    description: 'Produk baru dibuat (tambah massal).',
                    after: $this->productAuditPayload($product->fresh())
                );
            }
        });

        return to_route('products.index')
            ->with('success', 'Berhasil menambahkan '.count($rows).' produk.');
    }

    /**
     * Edit produk massal: semua produk yang cocok dengan pencarian +
     * filter kategori dalam satu tabel yang bisa diubah.
     */
    public function bulkEdit(Request $request)
    {
        $products = Product::when($request->search, function ($products, $search) {
            $products = $products->where(function ($query) use ($search) {
                $query->where('title', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            });
        })->when($request->filled('category_id'), function ($products) use ($request) {
            $products = $products->where('category_id', $request->integer('category_id'));
        })->with(['category', 'units']);
        // Edit massal memakai daftar+sortir yang sama dengan daftar produk;
        // tanpa pilihan sortir, urutan nama A-Z agar mudah dicari.
        $this->applyProductSort($products, $request->input('sort'), defaultNameAsc: true);
        $products = $products->get();

        return Inertia::render('Dashboard/Products/BulkEdit', [
            'products' => $products->map(function (Product $product) {
                $baseUnit = $product->units->firstWhere('pivot.is_base', true)
                    ?? $product->units->first();

                return [
                    'id' => $product->id,
                    'title' => $product->title,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'category_id' => $product->category_id,
                    'buy_price' => $product->buy_price,
                    'sell_price' => $product->sell_price,
                    'stock' => $product->stock,
                    'track_stock' => $product->track_stock,
                    'tax_type' => $product->tax_type ?? 'exclusive',
                    'tax_rate' => $product->tax_rate,
                    'is_composite' => $product->is_composite,
                    'unit_id' => $baseUnit?->id,
                    'conversion_factor' => $baseUnit?->pivot?->conversion_factor ?? 1,
                ];
            })->values(),
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'units' => Unit::orderBy('code')->get(['id', 'code', 'symbol']),
            'filters' => [
                'search' => $request->input('search', ''),
                'category_id' => $request->input('category_id', ''),
                'sort' => $this->validProductSort($request->input('sort')),
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
            ],
        ]);
    }

    /**
     * Simpan edit massal, semua-atau-tidak seperti tambah massal.
     * Stok tidak diedit di sini (stok berubah lewat mutasi/opname agar
     * ledger dan pivot gudang tetap sinkron); harga jual komposit
     * mengikuti komponennya sehingga tidak ditimpa.
     */
    public function bulkUpdate(Request $request)
    {
        $rows = $this->normalizeBulkRows($request->input('products'));

        $rules = ['products' => 'required|array|min:1|max:1000'];
        foreach ($rows as $i => $row) {
            $ignoreId = $row['id'] ?? null;
            $rules["products.{$i}.id"] = 'required|integer|distinct|exists:products,id';
            $rules["products.{$i}.title"] = 'required|string|max:255';
            $rules["products.{$i}.sku"] = ['required', 'string', 'max:255', 'distinct', Rule::unique('products', 'sku')->ignore($ignoreId)];
            $rules["products.{$i}.barcode"] = ['nullable', 'string', 'max:255', 'distinct', Rule::unique('products', 'barcode')->ignore($ignoreId)];
            $rules["products.{$i}.category_id"] = 'required|integer|exists:categories,id';
            $rules["products.{$i}.buy_price"] = 'required|integer|min:0';
            $rules["products.{$i}.sell_price"] = 'required|integer|min:0';
            $rules["products.{$i}.track_stock"] = 'nullable|boolean';
            $rules["products.{$i}.tax_type"] = 'nullable|in:exclusive,inclusive';
            $rules["products.{$i}.tax_rate"] = 'nullable|numeric|min:0|max:100';
            $rules["products.{$i}.unit_id"] = 'nullable|integer|exists:units,id';
            $rules["products.{$i}.conversion_factor"] = 'nullable|numeric|min:0.0001';
        }

        $validator = Validator::make(['products' => $rows], $rules, $this->bulkRowMessages());
        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                $product = Product::findOrFail($row['id']);
                $before = $this->productAuditPayload($product);

                $product->fill([
                    'title' => $row['title'],
                    'sku' => $row['sku'],
                    'barcode' => $row['barcode'] ?? null,
                    'category_id' => $row['category_id'],
                    'buy_price' => $row['buy_price'],
                    // Harga komposit diturunkan dari komponen; jangan ditimpa.
                    'sell_price' => $product->is_composite ? $product->sell_price : $row['sell_price'],
                    'track_stock' => $row['track_stock'] ?? $product->track_stock,
                    'tax_type' => $row['tax_type'] ?? $product->tax_type ?? 'exclusive',
                    'tax_rate' => $row['tax_rate'] ?? $product->tax_rate,
                ]);

                $changed = $product->isDirty();
                $product->save();

                if (! $product->is_composite && ! empty($row['unit_id'])) {
                    $changed = $this->applyBaseUnit($product, (int) $row['unit_id'], $row['conversion_factor'] ?? 1) || $changed;
                }

                if ($changed) {
                    $this->logProductUpdate($product, $before);
                }
            }
        });

        return back()->with('success', 'Berhasil memperbarui '.count($rows).' produk.');
    }

    /**
     * Hapus produk massal: yang bisa dihapus terhapus beserta gambarnya,
     * yang berelasi tidak terhapus dan gambarnya utuh. Ringkasan hasil
     * berhasil dan tidak berhasil ditampilkan terpisah.
     */
    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer',
        ], [
            'ids.required' => 'Pilih minimal satu produk untuk dihapus.',
        ]);
        if ($validator->fails()) {
            return back()->withErrors($validator);
        }

        $deleted = [];
        $failed = [];

        foreach (array_unique($request->input('ids')) as $id) {
            $product = Product::find($id);
            if (! $product) {
                $failed[] = "Produk #{$id} — tidak ditemukan.";

                continue;
            }

            if ($blocker = $product->deletionBlocker()) {
                $failed[] = $product->title.' — '.$blocker;

                continue;
            }

            $before = $this->productAuditPayload($product);
            $image = $product->image ? basename($product->image) : null;
            $title = $product->title;

            try {
                $product->delete();
            } catch (QueryException) {
                $failed[] = $title.' — Produk tidak dapat dihapus karena masih terhubung dengan data lain.';

                continue;
            }

            if ($image) {
                Storage::disk('local')->delete('public/products/'.$image);
            }

            $this->auditLogService->log(
                event: 'product.deleted',
                module: 'products',
                auditable: $product,
                description: 'Produk dihapus (hapus massal).',
                before: $before
            );

            $deleted[] = $title;
        }

        $redirect = back();
        if ($deleted) {
            $redirect->with('success', 'Berhasil menghapus '.count($deleted).' produk: '.implode(', ', $deleted).'.');
        }
        if ($failed) {
            $redirect->with('error', 'Tidak berhasil menghapus '.count($failed).' produk: '.implode(' ', $failed));
        }

        return $redirect;
    }

    private function validProductSort(mixed $sort): string
    {
        return in_array($sort, ['profit_desc', 'profit_asc', 'price_desc', 'price_asc', 'name_asc', 'name_desc', 'stock_desc', 'stock_asc'], true)
            ? $sort
            : '';
    }

    /**
     * Sortir daftar produk dari server agar pagination benar.
     * Profit per produk = harga jual satuan utama - modal (buy_price),
     * sama seperti indikator profit di kartu produk dan modal per unit
     * dasar saat checkout. Harga jual komposit tersimpan sudah turunan
     * komponen. Tanpa pilihan: terbaru (daftar) / nama A-Z (edit massal).
     */
    private function applyProductSort($query, mixed $sort, bool $defaultNameAsc = false): void
    {
        match ($this->validProductSort($sort)) {
            'profit_desc' => $query->orderByRaw('(sell_price - buy_price) DESC'),
            'profit_asc' => $query->orderByRaw('(sell_price - buy_price) ASC'),
            'price_desc' => $query->orderByDesc('sell_price'),
            'price_asc' => $query->orderBy('sell_price'),
            'name_asc' => $query->orderBy('title'),
            'name_desc' => $query->orderByDesc('title'),
            'stock_desc' => $query->orderByRaw($this->effectiveStockExpression().' DESC'),
            'stock_asc' => $query->orderByRaw($this->effectiveStockExpression().' ASC'),
            default => $defaultNameAsc ? $query->orderBy('title') : $query->latest(),
        };
        $query->orderBy('title')->orderBy('id');
    }

    /**
     * Stok efektif satuan dasar untuk sortir: produk biasa memakai
     * products.stock; produk tanpa lacak stok dianggap tak terbatas
     * (paling atas saat stok tertinggi, paling bawah saat terendah);
     * komposit diturunkan dari komponen terlacak paling sedikit
     * (floor stok komponen / qty), komposit tanpa komponen terlacak
     * juga tak terbatas, komposit tanpa komponen stoknya 0.
     */
    private function effectiveStockExpression(): string
    {
        return '(CASE'
            .' WHEN is_composite THEN COALESCE('
            .' (SELECT MIN(CAST(c.stock / CASE WHEN cpi.qty > 1 THEN cpi.qty ELSE 1 END AS INTEGER))'
            .' FROM composite_product_items cpi'
            .' JOIN products c ON c.id = cpi.component_product_id'
            .' WHERE cpi.composite_product_id = products.id AND c.track_stock = 1),'
            .' CASE WHEN EXISTS (SELECT 1 FROM composite_product_items'
            .' WHERE composite_product_id = products.id) THEN 2147483647 ELSE 0 END)'
            .' WHEN track_stock = 0 THEN 2147483647'
            .' ELSE stock END)';
    }

    private function normalizeBulkRows(mixed $rows): array
    {
        return collect(is_array($rows) ? $rows : [])
            ->map(function ($row) {
                $row = is_array($row) ? $row : [];
                foreach (['title', 'sku', 'barcode'] as $field) {
                    if (isset($row[$field]) && is_string($row[$field])) {
                        $row[$field] = trim($row[$field]);
                    }
                }
                if (($row['barcode'] ?? null) === '') {
                    $row['barcode'] = null;
                }

                return $row;
            })
            ->values()
            ->all();
    }

    private function bulkRowRules(): array
    {
        return [
            'products' => 'required|array|min:1|max:1000',
            'products.*.title' => 'required|string|max:255',
            'products.*.sku' => 'required|string|max:255|distinct|unique:products,sku',
            'products.*.barcode' => 'nullable|string|max:255|distinct|unique:products,barcode',
            'products.*.category_id' => 'required|integer|exists:categories,id',
            'products.*.buy_price' => 'required|integer|min:0',
            'products.*.sell_price' => 'required|integer|min:0',
            'products.*.stock' => 'required|integer|min:0',
            'products.*.track_stock' => 'nullable|boolean',
            'products.*.tax_type' => 'nullable|in:exclusive,inclusive',
            'products.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'products.*.unit_id' => 'nullable|integer|exists:units,id',
            'products.*.conversion_factor' => 'nullable|numeric|min:0.0001',
        ];
    }

    private function bulkRowMessages(): array
    {
        return [
            'products.required' => 'Minimal satu baris produk harus diisi.',
            'products.*.title.required' => 'Nama produk wajib diisi.',
            'products.*.sku.required' => 'SKU wajib diisi.',
            'products.*.sku.unique' => 'SKU sudah dipakai produk lain.',
            'products.*.sku.distinct' => 'SKU sama dengan baris lain.',
            'products.*.barcode.unique' => 'Barcode sudah dipakai produk lain.',
            'products.*.barcode.distinct' => 'Barcode sama dengan baris lain.',
            'products.*.category_id.required' => 'Kategori wajib dipilih.',
            'products.*.category_id.exists' => 'Kategori tidak ditemukan.',
            'products.*.buy_price.required' => 'Harga beli/modal wajib diisi.',
            'products.*.buy_price.integer' => 'Harga beli/modal harus angka bulat.',
            'products.*.buy_price.min' => 'Harga beli/modal tidak boleh negatif.',
            'products.*.sell_price.required' => 'Harga jual wajib diisi.',
            'products.*.sell_price.integer' => 'Harga jual harus angka bulat.',
            'products.*.sell_price.min' => 'Harga jual tidak boleh negatif.',
            'products.*.stock.required' => 'Stok awal wajib diisi.',
            'products.*.stock.integer' => 'Stok awal harus angka bulat.',
            'products.*.stock.min' => 'Stok awal tidak boleh negatif.',
            'products.*.tax_rate.numeric' => 'Persentase pajak harus angka.',
            'products.*.conversion_factor.numeric' => 'Konversi satuan harus angka.',
            'products.*.conversion_factor.min' => 'Konversi satuan harus lebih dari 0.',
        ];
    }

    /**
     * Jadikan $unitId satuan utama produk dengan MENGGANTI satuan utama
     * lama, bukan menambah baris satuan baru: produk BOX diubah jadi PCS
     * lewat edit massal berakhir dengan satuan utama PCS dan jumlah
     * satuan tetap, satuan tambahan lain dipertahankan. Bila satuan
     * tujuan sudah ada sebagai satuan tambahan, satuan itu naik jadi
     * utama (konversinya diperbarui) dan satuan utama lama turun jadi
     * tambahan, tanpa baris dobel. Mengembalikan true bila berubah.
     */
    private function applyBaseUnit(Product $product, int $unitId, mixed $conversionFactor): bool
    {
        $conversion = (float) $conversionFactor;
        $rows = DB::table('product_units')
            ->where('product_id', $product->id)
            ->get();
        $existing = $rows->firstWhere('unit_id', $unitId);
        // Tanpa baris is_base, baris pertama adalah yang ditampilkan
        // sebagai satuan utama di edit massal, jadi itu yang diganti.
        $currentBase = $rows->firstWhere('is_base', true) ?? $rows->first();

        if ($existing && $existing->is_base
            && abs((float) $existing->conversion_factor - $conversion) < 0.00001) {
            return false;
        }

        if ($existing) {
            DB::table('product_units')
                ->where('product_id', $product->id)
                ->update(['is_base' => false]);

            DB::table('product_units')
                ->where('product_id', $product->id)
                ->where('unit_id', $unitId)
                ->update([
                    'is_base' => true,
                    'conversion_factor' => $conversion,
                    'updated_at' => now(),
                ]);

            return true;
        }

        // Satuan tujuan belum ada: hapus baris satuan utama lama lalu
        // pasang satuan baru sebagai utama, jumlah satuan tetap.
        if ($currentBase) {
            DB::table('product_units')
                ->where('product_id', $product->id)
                ->where('unit_id', $currentBase->unit_id)
                ->delete();
        }

        DB::table('product_units')
            ->where('product_id', $product->id)
            ->update(['is_base' => false]);

        $product->units()->attach($unitId, [
            'is_base' => true,
            'conversion_factor' => $conversion,
            'buy_price' => $product->buy_price,
            'sell_price' => $product->sell_price,
        ]);

        return true;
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
