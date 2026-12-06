<?php

namespace App\Support\Inertia;

use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\QuickCashNominal;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use App\Services\PayableAgingService;
use App\Services\ReceiptDisplayService;
use App\Services\ReceivableService;
use App\Support\CurrentPasswordConfirmation;
use App\Support\ProductionSecurityBaseline;
use App\Support\Timezone;
use App\Support\TransactionId;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SharedProps
{
    public function __construct(
        private OutletAccessService $outletAccess,
        private CashierShiftService $cashierShiftService,
        private PayableAgingService $payableAgingService,
        private ReceivableService $receivableService,
    ) {}

    public function share(Request $request): array
    {
        $user = $request->user();
        $warehouseIds = $user ? $this->outletAccess->warehousesFor($user)->pluck('id') : collect();
        $availableOutlets = $user ? $this->outletAccess->accessibleOutlets($user) : collect();
        $outletIds = $availableOutlets->pluck('id');
        $includeLegacy = $user && Outlet::active()->count() <= 1;
        $activeShift = $user ? $this->activeShift($user) : null;
        $activeOutlet = $user ? $this->outletAccess->activeOutlet($request) : null;
        $storeOutlet = $activeShift?->warehouse?->outlet ?? $activeOutlet;

        return [
            'auth' => $this->auth($user, $activeShift, $activeOutlet, $availableOutlets),
            'locale' => $this->locale(),
            'lowStockNotifications' => $user ? $this->lowStockNotifications($user, $warehouseIds, $includeLegacy) : [],
            'expiringBatchNotifications' => $user ? $this->expiringBatchNotifications($warehouseIds) : [],
            'receivableNotifications' => $user ? $this->receivableNotifications($warehouseIds) : [],
            'payableNotifications' => $user ? $this->payableNotifications($warehouseIds) : [],
            'payableAgingSummary' => $user ? $this->payableAgingService->getAgingSummary($warehouseIds) : null,
            'receivableAgingSummary' => $user ? $this->receivableService->getAgingSummary($warehouseIds) : null,
            'activeCashierShift' => $this->activeCashierShift($activeShift),
            'storeProfile' => $this->storeProfile($storeOutlet),
            'appSettings' => $this->appSettings($storeOutlet),
            'quickCashNominals' => $this->quickCashNominals(),
            'printerSettings' => $this->printerSettings($storeOutlet),
            'receiptSettings' => $this->receiptSettings($storeOutlet),
            'pendingApprovalCount' => $user ? $this->pendingApprovalCount($user, $warehouseIds, $includeLegacy) : 0,
            'pendingDineOrdersCount' => $user ? $this->pendingDineOrdersCount($user, $outletIds) : 0,
            'appVersion' => config('app.version'),
            'security' => $this->security($request),
        ];
    }

    private function auth(?User $user, ?CashierShift $activeShift, ?Outlet $activeOutlet, Collection $availableOutlets): array
    {
        return [
            'user' => $user,
            'permissions' => $user ? $user->getPermissions() : [],
            'super' => $user ? $user->isSuperAdmin() : false,
            'completedTours' => $user?->completed_tours ?? [],
            'currentOutlet' => $activeOutlet?->only(['id', 'code', 'name']),
            'outlets' => $availableOutlets->map(fn (Outlet $outlet) => $outlet->only(['id', 'code', 'name']))->values(),
            'outletLocked' => (bool) $activeShift,
        ];
    }

    private function locale(): array
    {
        return [
            'current' => app()->getLocale(),
            'available' => ['id', 'en'],
            'names' => [
                'id' => 'Indonesia',
                'en' => 'English',
            ],
        ];
    }

    private function activeShift(User $user): ?CashierShift
    {
        return CashierShift::query()
            ->with('user:id,name', 'warehouse:id,code,name,outlet_id', 'warehouse.outlet')
            ->open()
            ->where('user_id', $user->id)
            ->latest('opened_at')
            ->first();
    }

    private function activeCashierShift(?CashierShift $activeShift): ?array
    {
        return $activeShift
            ? $this->cashierShiftService->summarizeForDisplay($activeShift)
            : null;
    }

    private function lowStockNotifications(User $user, Collection $warehouseIds, bool $includeLegacy): Collection
    {
        $userId = $user->id;

        return Product::query()
            ->leftJoinSub(
                DB::table('product_warehouse')
                    ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->groupBy('product_id'),
                'warehouse_totals',
                fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
            )
            ->where('min_stock', '>', 0)
            ->where('products.track_stock', true)
            ->where(function ($query) use ($includeLegacy) {
                $query->whereColumn('warehouse_totals.warehouse_stock', '<=', 'min_stock');
                if ($includeLegacy) {
                    $query->orWhere(function ($legacy) {
                        $legacy->whereNull('warehouse_totals.warehouse_stock')
                            ->whereColumn('stock', '<=', 'min_stock');
                    });
                }
            })
            ->whereNotExists(function ($query) use ($userId) {
                $query->selectRaw('1')
                    ->from('product_notification_reads as pr')
                    ->whereColumn('pr.product_id', 'products.id')
                    ->where('pr.user_id', $userId)
                    ->whereColumn('pr.updated_at', '>=', 'products.updated_at');
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get(['products.id', 'title', DB::raw('COALESCE(warehouse_totals.warehouse_stock, products.stock) as warehouse_stock'), 'updated_at'])
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'title' => $product->title,
                    'stock' => (int) $product->warehouse_stock,
                    'time' => optional($product->updated_at)->diffForHumans(),
                ];
            });
    }

    private function expiringBatchNotifications(Collection $warehouseIds): Collection
    {
        return ProductBatch::with('product:id,title')
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('stock', '>', 0)
            ->whereNotNull('expired_at')
            ->whereBetween('expired_at', [now(), now()->addDays(30)])
            ->orderBy('expired_at')
            ->limit(10)
            ->get()
            ->map(function ($batch) {
                return [
                    'id' => $batch->id,
                    'title' => $batch->product?->title,
                    'batch_number' => $batch->batch_number,
                    'stock' => (int) $batch->stock,
                    'time' => optional($batch->expired_at)->diffForHumans(),
                ];
            });
    }

    private function receivableNotifications(Collection $warehouseIds): Collection
    {
        return $this->receivableService->scopeQuery(Receivable::query(), $warehouseIds)
            ->whereNot('status', 'paid')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', now()->addDays(3))
            ->orderBy('due_date')
            ->limit(5)
            ->get(['id', 'invoice', 'customer_id', 'due_date', 'total', 'paid', 'status'])
            ->map(function ($item) {
                $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                return [
                    'id' => $item->id,
                    'title' => "Piutang: {$item->invoice}",
                    'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                    'time' => optional($item->due_date)->diffForHumans(),
                    'status' => $item->status?->value,
                    'aging_bucket' => $item->aging_bucket,
                ];
            });
    }

    private function payableNotifications(Collection $warehouseIds): Collection
    {
        return $this->payableAgingService->scopeQuery(Payable::query(), $warehouseIds)
            ->whereNot('status', 'paid')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', now()->addDays(3))
            ->orderBy('due_date')
            ->limit(5)
            ->get(['id', 'document_number', 'due_date', 'total', 'paid', 'status'])
            ->map(function ($item) {
                $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                return [
                    'id' => $item->id,
                    'title' => "Hutang: {$item->document_number}",
                    'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                    'time' => optional($item->due_date)->diffForHumans(),
                    'status' => $item->status?->value,
                    'aging_bucket' => $item->aging_bucket,
                ];
            });
    }

    private function pendingApprovalCount(User $user, Collection $warehouseIds, bool $includeLegacy): int
    {
        if (! $user->can('discounts-approve')) {
            return 0;
        }

        $key = sprintf(
            'inertia:pending-approval:%d:%s:%d',
            $user->id,
            $this->outletKey($warehouseIds),
            $includeLegacy ? 1 : 0
        );

        return $this->remember($key, function () use ($warehouseIds, $includeLegacy) {
            return Transaction::query()
                ->where('discount_approval_status', 'pending')
                ->where(function ($query) use ($warehouseIds, $includeLegacy) {
                    if ($warehouseIds->isEmpty()) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereIn('warehouse_id', $warehouseIds);
                        if ($includeLegacy) {
                            $query->orWhereNull('warehouse_id');
                        }
                    }
                })
                ->count();
        });
    }

    private function pendingDineOrdersCount(User $user, Collection $outletIds): int
    {
        if (! $user->can('dine-orders-access')) {
            return 0;
        }

        $key = sprintf('inertia:pending-dine:%d:%s', $user->id, $this->outletKey($outletIds));

        return $this->remember($key, function () use ($outletIds) {
            return DineOrder::query()
                ->pending()
                ->whereHas('table.area', function ($query) use ($outletIds) {
                    if ($outletIds->isEmpty()) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereIn('outlet_id', $outletIds);
                    }
                })
                ->count();
        });
    }

    private function storeProfile(?Outlet $outlet): array
    {
        $storeProfile = [
            'name' => 'Dikasir',
            'logo' => null,
            'address' => '',
            'phone' => '',
            'email' => '',
            'website' => '',
            'city' => '',
        ];

        if (! Schema::hasTable('settings')) {
            return $storeProfile;
        }

        $logo = $this->assetUrl(Setting::getForOutlet('store_logo', $outlet));

        return [
            'name' => Setting::getForOutlet('store_name', $outlet, 'Dikasir'),
            'logo' => $logo,
            'address' => Setting::getForOutlet('store_address', $outlet, ''),
            'phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'email' => Setting::getForOutlet('store_email', $outlet, ''),
            'website' => Setting::getForOutlet('store_website', $outlet, ''),
            'city' => Setting::getForOutlet('store_city', $outlet, ''),
        ];
    }

    /**
     * Pengaturan umum global untuk semua halaman (termasuk login):
     * title website (fallback "Dikasir"), logo web (fallback logo
     * toko, lalu null = logo bawaan), favicon (null = favicon
     * bawaan), zona waktu efektif, dan prefix ID transaksi efektif.
     */
    private function appSettings(?Outlet $outlet): array
    {
        // Satu query untuk semua key (shared props sensitif query);
        // tabel settings belum ada (pra-migrasi) = nilai bawaan.
        try {
            $rows = DB::table('settings')
                ->whereIn('key', ['website_title', 'web_logo', 'favicon', 'timezone', 'transaction_id_prefix', 'store_logo'])
                ->where(function ($query) use ($outlet) {
                    $query->whereNull('outlet_id');
                    if ($outlet) {
                        $query->orWhere('outlet_id', $outlet->id);
                    }
                })
                ->get(['key', 'value', 'outlet_id']);
        } catch (\Throwable) {
            $rows = collect();
        }

        $global = $rows->whereNull('outlet_id')->pluck('value', 'key');
        $storeLogo = $outlet
            ? ($rows->firstWhere(fn ($row) => $row->key === 'store_logo' && (int) $row->outlet_id === $outlet->id)?->value
                ?? $global->get('store_logo'))
            : $global->get('store_logo');

        return [
            'websiteTitle' => trim((string) ($global->get('website_title') ?? '')) ?: 'Dikasir',
            'webLogo' => $this->assetUrl($global->get('web_logo'))
                ?? $this->assetUrl($storeLogo),
            'favicon' => $this->assetUrl($global->get('favicon')),
            'timezone' => Timezone::current($global->get('timezone') ?? ''),
            'transactionIdPrefix' => TransactionId::prefix($global->get('transaction_id_prefix') ?? ''),
        ];
    }

    /** Nominal cepat aktif terurut (array int) untuk tombol POS. */
    private function quickCashNominals(): array
    {
        try {
            return QuickCashNominal::activeAmounts();
        } catch (\Throwable) {
            return [];
        }
    }

    private function assetUrl(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http') || str_starts_with($path, '/storage')) {
            return $path;
        }

        return asset('storage/'.ltrim($path, '/'));
    }

    private function printerSettings(?Outlet $outlet): array
    {
        if (! Schema::hasTable('settings')) {
            return [
                'autoPrint' => false,
                'paperSize' => '80mm',
            ];
        }

        return [
            'autoPrint' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
            'paperSize' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
        ];
    }

    private function receiptSettings(?Outlet $outlet): array
    {
        return app(ReceiptDisplayService::class)->sharedForOutlet($outlet);
    }

    private function security(Request $request): array
    {
        $securityWarnings = [];
        $stepUpFreshUntil = null;

        if ($request->user()) {
            $securityWarnings = ProductionSecurityBaseline::issues();

            // Sesi konfirmasi password popup berlaku 30 menit; UI
            // memakai nilai ini untuk tidak menampilkan popup selama
            // sesi masih berlaku.
            $stepUpFreshUntil = CurrentPasswordConfirmation::freshUntil($request);
        }

        return [
            'warnings' => $securityWarnings,
            'publicRegistrationEnabled' => config('security.auth.public_registration'),
            'stepUpFreshUntil' => $stepUpFreshUntil,
        ];
    }

    private function remember(string $key, Closure $callback): mixed
    {
        if (app()->environment('testing')) {
            return $callback();
        }

        return Cache::remember($key, 60, $callback);
    }

    private function outletKey(Collection $ids): string
    {
        return $ids->map(fn ($id) => (int) $id)->sort()->implode(',');
    }
}
