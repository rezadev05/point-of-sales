<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Product extends Model
{
    use HasFactory;

    protected $casts = [
        'id' => 'integer',
        'category_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'buy_price' => 'integer',
        'sell_price' => 'integer',
        'stock' => 'integer',
        'tax_rate' => 'decimal:2',
        'min_stock' => 'integer',
        'max_stock' => 'integer',
        'is_composite' => 'boolean',
        'track_stock' => 'boolean',
    ];

    protected $fillable = [
        'image',
        'barcode',
        'sku',
        'title',
        'description',
        'buy_price',
        'sell_price',
        'category_id',
        'stock',
        'tax_type',
        'tax_rate',
        'min_stock',
        'max_stock',
        'is_composite',
        'track_stock',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class)
            ->withPivot('stock')
            ->using(ProductWarehouse::class)
            ->withTimestamps();
    }

    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'product_units')
            ->withPivot(['is_base', 'conversion_factor', 'buy_price', 'sell_price', 'barcode', 'sku_suffix'])
            ->using(ProductUnit::class)
            ->withTimestamps();
    }

    public function baseUnit(): ?Unit
    {
        return $this->units()->wherePivot('is_base', true)->first();
    }

    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'composite_product_items', 'composite_product_id', 'component_product_id')
            ->withPivot('qty')
            ->withTimestamps();
    }

    public function compositeOf(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'composite_product_items', 'component_product_id', 'composite_product_id');
    }

    /** Harga jual komposit = jumlah harga jual komponen x qty komponen. */
    public function compositeSellPrice(): int
    {
        if (! $this->is_composite) {
            return (int) $this->sell_price;
        }

        $components = $this->relationLoaded('components')
            ? $this->components
            : $this->components()->get();

        return (int) round($components->sum(
            fn ($component) => (int) $component->sell_price * (float) $component->pivot->qty
        ));
    }

    /**
     * Komposit melacak stok hanya bila ada komponen yang melacak stok.
     * Semua komponen tanpa lacak stok = stok tak terbatas (null).
     */
    public function compositeTracksStock(): bool
    {
        if (! $this->is_composite) {
            return $this->tracksStock();
        }

        $components = $this->relationLoaded('components')
            ? $this->components
            : $this->components()->get();

        return $components->isEmpty()
            || $components->contains(fn ($component) => $component->tracksStock());
    }

    /**
     * Stok komposit diturunkan dari komponen yang melacak stok. Dengan
     * $warehouseId, yang dihitung stok pivot product_warehouse komponen
     * di gudang itu (stok operasional POS); tanpa itu, total semua gudang.
     * Null berarti tak terbatas: semua komponen tanpa lacak stok.
     */
    public function compositeStock(?int $warehouseId = null): ?int
    {
        if (! $this->is_composite) {
            return $warehouseId
                ? (int) ($this->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                : $this->stockTotal();
        }

        $components = $this->relationLoaded('components')
            ? $this->components
            : $this->components()->get();

        if ($components->isEmpty()) {
            return 0;
        }

        $minStock = null;
        foreach ($components as $component) {
            if (! $component->tracksStock()) {
                continue;
            }

            $componentStock = $warehouseId
                ? (int) ($component->relationLoaded('warehouses')
                    ? ($component->warehouses->firstWhere('id', $warehouseId)?->pivot->stock ?? 0)
                    : ($component->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0))
                : $component->stockTotal();
            $available = (int) floor($componentStock / max(1, (float) $component->pivot->qty));
            $minStock = $minStock === null ? $available : min($minStock, $available);
        }

        return $minStock;
    }

    public function stockOpnameItems()
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function stockMutations()
    {
        return $this->hasMany(StockMutation::class);
    }

    public function salesReturnItems()
    {
        return $this->hasMany(SalesReturnItem::class);
    }

    public function pricingRules()
    {
        return $this->hasMany(PricingRule::class);
    }

    public function modifierGroups()
    {
        return $this->belongsToMany(ModifierGroup::class, 'product_modifier_groups')
            ->withPivot(['sort_order', 'is_active'])
            ->withTimestamps()
            ->orderBy('product_modifier_groups.sort_order');
    }

    public function modifierOverrides()
    {
        return $this->hasMany(ProductModifierOverride::class);
    }

    public function tracksStock(): bool
    {
        return (bool) ($this->track_stock ?? true);
    }

    public function stockTotal(): int
    {
        return (int) $this->warehouses()->sum('product_warehouse.stock');
    }

    public function isLowStock(?int $warehouseId = null): bool
    {
        if (! $this->tracksStock() || $this->min_stock <= 0) {
            return false;
        }
        $stock = $warehouseId
            ? (int) ($this->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : $this->stockTotal();

        return $stock <= $this->min_stock;
    }

    public function suggestedOrderQty(?int $warehouseId = null): int
    {
        if ($this->max_stock <= 0 || $this->min_stock <= 0) {
            return 0;
        }

        $stock = $warehouseId
            ? (int) ($this->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : $this->stockTotal();

        return max(0, $this->max_stock - $stock);
    }

    /**
     * Alasan produk tidak boleh dihapus, atau null bila boleh.
     *
     * Hanya relasi yang foreign key-nya restrict/no-action yang
     * menghalangi; relasi cascade/nullOnDelete dibersihkan database.
     * Pemeriksaan ini harus jalan SEBELUM file gambar disentuh, supaya
     * penolakan tidak meninggalkan produk tanpa gambar.
     */
    public function deletionBlocker(): ?string
    {
        $blockers = [
            ['transaction_details', 'product_id', 'Produk tidak dapat dihapus karena sudah digunakan dalam transaksi.'],
            ['purchase_order_items', 'product_id', 'Produk tidak dapat dihapus karena sudah digunakan dalam pesanan pembelian.'],
            ['goods_receiving_items', 'product_id', 'Produk tidak dapat dihapus karena sudah digunakan dalam penerimaan barang.'],
            ['supplier_return_items', 'product_id', 'Produk tidak dapat dihapus karena sudah digunakan dalam retur supplier.'],
            ['stock_transfer_items', 'product_id', 'Produk tidak dapat dihapus karena sudah digunakan dalam transfer stok.'],
            ['product_batches', 'product_id', 'Produk tidak dapat dihapus karena masih memiliki data batch stok.'],
            ['composite_product_items', 'component_product_id', 'Produk tidak dapat dihapus karena masih menjadi komponen produk komposit lain.'],
            ['carts', 'product_id', 'Produk tidak dapat dihapus karena masih ada di keranjang kasir.'],
        ];

        foreach ($blockers as [$table, $column, $message]) {
            if (DB::table($table)->where($column, $this->id)->exists()) {
                return $message;
            }
        }

        return null;
    }

    protected function image(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value ? asset('/storage/products/'.$value) : null,
        );
    }
}
