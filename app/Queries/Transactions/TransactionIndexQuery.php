<?php

namespace App\Queries\Transactions;

use App\Enums\SalesReturnStatus;
use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DineSession;
use App\Models\DiningTable;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\LoyaltyService;
use App\Services\ModifierService;
use App\Services\OutletAccessService;
use App\Services\PricingService;
use App\Services\TransactionFieldService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class TransactionIndexQuery
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
        private readonly ModifierService $modifierService,
        private readonly OutletAccessService $outletAccessService,
    ) {}

    public function posScreenData(User $user): array
    {
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($user->id);
        $activeShift?->load('warehouse.outlet');
        $warehouseId = $activeShift?->warehouse_id;
        $outlet = $activeShift?->warehouse?->outlet;

        $carts = Cart::with(['product', 'modifiers'])
            ->where('cashier_id', $user->id)
            ->active()
            ->latest()
            ->get();

        $initialPricingPreview = $this->loyaltyService->previewCheckout(
            $this->pricingService->previewCart($carts, null, null, $outlet)
        );

        $heldCarts = Cart::with('product:id,title,sell_price,image')
            ->where('cashier_id', $user->id)
            ->held()
            ->get()
            ->groupBy('hold_id')
            ->map(function ($items, $holdId) {
                $first = $items->first();

                return [
                    'hold_id' => $holdId,
                    'label' => $first->hold_label,
                    'held_at' => $first->held_at?->toISOString(),
                    'items_count' => $items->sum('qty'),
                    'total' => $items->sum('price'),
                ];
            })
            ->values();

        $customers = Customer::latest()->get();

        $products = Product::with([
            'category:id,name',
            'units',
            'modifierGroups.modifiers',
            'modifierOverrides',
            // Komposit: harga & stok diturunkan dari komponen, bukan
            // sell_price/stock produknya sendiri (tersimpan 0).
            'components.warehouses' => fn ($q) => $q->when(
                $warehouseId,
                fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId)
            ),
        ])
            ->select('id', 'barcode', 'title', 'description', 'image', 'buy_price', 'sell_price', 'stock', 'category_id', 'is_composite', 'track_stock')
            ->when($warehouseId, function ($q) use ($warehouseId) {
                $q->where(function ($sub) use ($warehouseId) {
                    $sub->where('track_stock', false)
                        ->orWhere('is_composite', true)
                        ->orWhereHas('warehouses', fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId)
                            ->where('product_warehouse.stock', '>', 0));
                });
            }, function ($q) {
                $q->where(fn ($sub) => $sub->where('track_stock', false)
                    ->orWhere('is_composite', true)
                    ->orWhere('stock', '>', 0));
            })
            ->orderBy('title')
            ->get()
            // Komposit tanpa stok komponen yang cukup tidak bisa dijual,
            // sama seperti produk biasa yang stoknya habis.
            ->filter(fn (Product $product) => ! $product->is_composite
                || ($stock = $product->compositeStock($warehouseId)) === null
                || $stock > 0)
            ->values();
        $pricingBadges = $this->pricingService->previewProducts($products, null, null, $outlet);
        $products = $products->map(function (Product $product) use ($pricingBadges, $warehouseId) {
            $pricing = $pricingBadges->get($product->id);
            $row = $product->toArray();
            unset($row['components']);

            if ($product->is_composite) {
                $row['sell_price'] = $product->compositeSellPrice();
                $row['stock'] = $product->compositeStock($warehouseId);
                $row['track_stock'] = $product->compositeTracksStock();
            }

            return [
                ...$row,
                'units' => $product->units->map(fn ($u) => [
                    'unit_id' => $u->id,
                    'code' => $u->code,
                    'is_base' => (bool) $u->pivot->is_base,
                    'conversion_factor' => (float) $u->pivot->conversion_factor,
                    'sell_price' => (int) $u->pivot->sell_price,
                    'barcode' => $u->pivot->barcode,
                ]),
                'pricing_badge' => $pricing && ! empty($pricing['pricing_rule']) ? [
                    'label' => $pricing['pricing_rule']['label'],
                    'promo_price' => $pricing['pricing_rule']['price_context']
                        ? $pricing['effective_unit_price']
                        : null,
                    'base_price' => $pricing['base_unit_price'],
                    'kind' => $pricing['pricing_rule']['kind'],
                ] : null,
                'has_modifiers' => $this->modifierService->attachableGroups($product)->isNotEmpty(),
                'modifier_groups' => $this->modifierService->attachableGroups($product)->map(fn ($group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'selection_type' => $group->selection_type,
                    'min_select' => (int) $group->min_select,
                    'max_select' => $group->max_select !== null ? (int) $group->max_select : null,
                    'options' => $group->modifiers->map(fn ($modifier) => [
                        'id' => $modifier->id,
                        'name' => $modifier->name,
                        'price_delta' => (int) $modifier->effective_price_delta,
                        'is_default' => (bool) $modifier->is_default,
                    ])->values(),
                ])->values(),
            ];
        });

        $categories = Category::select('id', 'name', 'image')
            ->orderBy('name')
            ->get();

        $paymentSetting = PaymentSetting::forOutlet($outlet);

        $carts_total = 0;
        foreach ($carts as $cart) {
            $carts_total += $cart->price;
        }

        $defaultGateway = $paymentSetting?->default_gateway ?? 'cash';
        if (
            $defaultGateway !== 'cash'
            && (! $paymentSetting || ! $paymentSetting->isGatewayReady($defaultGateway))
        ) {
            $defaultGateway = 'cash';
        }

        $bankAccounts = BankAccount::active()->forOutlet($outlet)->ordered()->get();

        $dineEnabled = Setting::getBool('dine_in_enabled', true);
        $dineTables = $dineEnabled
            ? DiningTable::with('area')->active()->orderBy('name')->get()
            : collect();
        $dineSessions = $dineEnabled
            ? DineSession::with(['bills:id,dine_session_id,sequence,status,grand_total'])
                ->where('status', DineSession::STATUS_OPEN)
                ->get()
            : collect();

        return [
            'carts' => $carts,
            'carts_total' => $carts_total,
            'heldCarts' => $heldCarts,
            'customers' => $customers,
            'products' => $products,
            'categories' => $categories,
            'initialPricingPreview' => $initialPricingPreview,
            'paymentGateways' => $paymentSetting?->enabledGateways($outlet) ?? [],
            'defaultPaymentGateway' => $defaultGateway,
            'bankAccounts' => $bankAccounts,
            'warehouses' => $this->outletAccessService->salesWarehousesFor($user)->values(),
            'shiftSummary' => $this->cashierShiftService->summarizeForDisplay($activeShift),
            'loyaltyTierOptions' => $this->loyaltyService->tierOptions(),
            'dineTables' => $dineTables,
            'dineSessions' => $dineSessions,
            'transactionFields' => app(TransactionFieldService::class)->serializeVisibleFields(),
        ];
    }

    public function history(User $user, array $filters, int $perPage): array
    {
        $salesReturnTablesReady = Schema::hasTable('sales_returns') && Schema::hasTable('sales_return_items');

        $transactions = $this->paginate($user, $filters, $perPage, $salesReturnTablesReady);

        $transactions->through(function (Transaction $transaction) use ($salesReturnTablesReady) {
            $canCreateSalesReturn = false;

            if ($salesReturnTablesReady) {
                $allReturned = true;

                foreach ($transaction->details as $detail) {
                    $returnedQty = (int) $detail->salesReturnItems
                        ->filter(fn ($item) => $item->salesReturn?->status === SalesReturnStatus::Completed)
                        ->sum('qty_return');

                    if ($returnedQty < (int) $detail->qty) {
                        $allReturned = false;
                        break;
                    }
                }

                $canCreateSalesReturn = $transaction->details->isNotEmpty() && ! $allReturned;
            }

            return [
                ...$transaction->toArray(),
                'can_create_sales_return' => $canCreateSalesReturn,
            ];
        });

        return [
            'transactions' => $transactions,
            'filters' => $filters,
            'salesReturnFeatureReady' => $salesReturnTablesReady,
            'warehouses' => $this->outletAccessService->warehousesFor($user),
        ];
    }

    /**
     * Semua baris riwayat transaksi (tanpa paginasi) untuk export Excel.
     * Filter dan batasan akses gudang/kasir sama persis dengan halaman
     * riwayat, jadi isi file = isi yang terlihat di layar.
     */
    public function historyExportRows(User $user, array $filters): Collection
    {
        return $this->baseHistoryQuery($user, $filters)
            ->with('tenders:id,transaction_id,method,amount')
            ->orderByDesc('created_at')
            ->get();
    }

    public function paginate(User $user, array $filters, int $perPage, bool $includeSalesReturnContext = false): LengthAwarePaginator
    {
        $query = $this->baseHistoryQuery($user, $filters, $includeSalesReturnContext)
            ->orderByDesc('created_at');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Query dasar halaman riwayat: relasi, batasan gudang yang boleh
     * diakses user, batasan kasir (non super-admin hanya melihat
     * transaksinya sendiri), plus filter invoice/tanggal/gudang.
     */
    protected function baseHistoryQuery(User $user, array $filters, bool $includeSalesReturnContext = false): Builder
    {
        $query = Transaction::query()
            ->with([
                'cashier:id,name',
                'warehouse:id,code,name',
                'cashierShift:id,opened_at,status',
                'customer:id,name',
                'receivable',
            ])
            ->withSum('details as total_items', 'qty')
            ->withSum('profits as total_profit', 'total');

        $warehouseIds = $this->outletAccessService->warehousesFor($user)->pluck('id');
        $query->where(function (Builder $builder) use ($warehouseIds) {
            $builder->whereIn('warehouse_id', $warehouseIds);

            if (Outlet::active()->count() <= 1) {
                $builder->orWhereNull('warehouse_id');
            }
        });

        if ($includeSalesReturnContext) {
            $query->with('details.salesReturnItems.salesReturn:id,status');
        }

        $query->forCashier($user->isSuperAdmin() ? null : $user->id);

        $query
            ->when($filters['invoice'] ?? null, function (Builder $builder, $invoice) {
                $builder->where('invoice', 'like', '%'.$invoice.'%');
            })
            ->createdBetween($filters['start_date'] ?? null, $filters['end_date'] ?? null)
            ->forWarehouse($filters['warehouse_id'] ?? null);

        return $query;
    }

    public function findByInvoice(string $invoice, array $relations = []): ?Transaction
    {
        return Transaction::with($relations)
            ->where('invoice', $invoice)
            ->first();
    }
}
