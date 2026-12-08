<?php

namespace App\Http\Controllers\Apps\System;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Profit;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Queries\Dashboard\PaymentMethodSummaryQuery;
use App\Queries\Reports\Concerns\CompletedReturns;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    use CompletedReturns;

    public function index(CashierShiftService $cashierShiftService, OutletAccessService $outletAccessService, PaymentMethodSummaryQuery $paymentMethodSummaryQuery)
    {
        $warehouseIds = $outletAccessService->warehousesFor(request()->user())->pluck('id');
        $activeOutlet = $outletAccessService->activeOutlet(request());
        if ($activeOutlet) {
            $warehouseIds = $outletAccessService->warehousesFor(request()->user())
                ->where('outlet_id', $activeOutlet->id)
                ->pluck('id');
        }
        $includeLegacy = Outlet::active()->count() <= 1;
        $scope = fn ($query, $column = 'warehouse_id') => $query->where(function ($q) use ($warehouseIds, $includeLegacy, $column) {
            $q->whereIn($column, $warehouseIds);
            if ($includeLegacy) {
                $q->orWhereNull($column);
            }
        });
        $scopeTransactions = fn ($query) => $scope($query);
        $scopeProfits = fn ($query) => $query->whereHas('transaction', fn ($q) => $scope($q));
        $scopeDetails = fn ($query) => $query->whereHas('transaction', fn ($q) => $scope($q));
        // Pendapatan neto: grand_total dikurangi retur yang sudah selesai
        // (retur draft tidak dihitung). Keuntungan tidak disentuh karena
        // sudah benar lewat tabel profits.
        $netRevenue = fn ($query) => (int) round($query
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->selectRaw('COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as total')
            ->first()?->total ?? 0);

        $totalCategories = Category::count();
        $totalProducts = Product::count();
        $totalTransactions = $scopeTransactions(Transaction::query())->count();
        $totalCustomers = Customer::count();
        $totalRevenue = $netRevenue($scopeTransactions(Transaction::query()));
        $totalProfit = $scopeProfits(Profit::query())->sum('total');
        $averageOrder = $totalTransactions > 0 ? $totalRevenue / $totalTransactions : 0;

        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();
        $monthStart = Carbon::now()->startOfMonth();
        $monthEnd = Carbon::now()->endOfMonth();

        $todayTransactions = $scopeTransactions(Transaction::where('created_at', '>=', $todayStart)->where('created_at', '<=', $todayEnd))->count();

        // New: Today's Sales and Profit
        $todaySales = $netRevenue($scopeTransactions(Transaction::where('created_at', '>=', $todayStart)->where('created_at', '<=', $todayEnd)));
        $todayProfit = $scopeProfits(Profit::where('created_at', '>=', $todayStart)->where('created_at', '<=', $todayEnd))->sum('total');

        // New: Monthly Target (from settings)
        $monthlyTarget = Setting::getForOutlet(
            'monthly_sales_target',
            $outletAccessService->activeOutlet(request()),
            0
        );
        $currentMonthSales = $netRevenue($scopeTransactions(Transaction::where('created_at', '>=', $monthStart)->where('created_at', '<=', $monthEnd)));

        $revenueTrend = $scopeTransactions(Transaction::selectRaw('DATE(transactions.created_at) as date, COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as total'))
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->groupBy('date')
            ->orderBy('date', 'desc')
            ->take(12)
            ->get()
            ->map(function ($row) {
                return [
                    'date' => $row->date,
                    'label' => Carbon::parse($row->date)->format('d M'),
                    'total' => (int) $row->total,
                ];
            })
            ->reverse()
            ->values();

        $topProducts = $scopeDetails(TransactionDetail::select('product_id', DB::raw('SUM(qty) - COALESCE(SUM(ret.qty_returned), 0) as qty'), DB::raw('SUM(transaction_details.price) - COALESCE(SUM(ret.returned_total), 0) as total'))
            ->leftJoinSub($this->completedReturnsByDetail(), 'ret', fn ($join) => $join->on('ret.transaction_detail_id', '=', 'transaction_details.id')))
            ->with('product:id,title,sku')
            ->groupBy('product_id')
            ->orderByDesc('qty')
            ->take(3)
            ->get()
            ->map(function ($detail) {
                return [
                    'name' => $detail->product?->title ?? 'Produk terhapus',
                    'sku' => $detail->product?->sku ?? '-',
                    'qty' => (int) $detail->qty,
                    'total' => (int) $detail->total,
                ];
            });

        // New: Low Stock Products (stock < 10)
        $lowStockProducts = Product::query()
            ->joinSub(
                DB::table('product_warehouse')
                    ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->groupBy('product_id'),
                'warehouse_totals',
                fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
            )
            ->where(function ($q) use ($includeLegacy) {
                $q->where('warehouse_totals.warehouse_stock', '<', 10);
                if ($includeLegacy) {
                    $q->orWhere(function ($legacy) {
                        $legacy->whereNull('warehouse_totals.warehouse_stock')->where('products.stock', '<', 10);
                    });
                }
            })
            ->orderBy('warehouse_totals.warehouse_stock')
            ->take(5)
            ->get(['products.*', DB::raw('COALESCE(warehouse_totals.warehouse_stock, products.stock) as warehouse_stock')])
            ->map(function ($product) {
                return [
                    'name' => $product->title,
                    'stock' => (int) $product->warehouse_stock,
                    'image' => $product->image,
                ];
            });

        // New: Slow Moving Products (no sales in 30 days)
        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $recentlySoldProductIds = $scopeDetails(TransactionDetail::where('transaction_details.created_at', '>=', $thirtyDaysAgo))
            ->distinct()
            ->pluck('product_id');

        $slowMovingProducts = Product::query()
            ->joinSub(
                DB::table('product_warehouse')
                    ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->groupBy('product_id'),
                'warehouse_totals',
                fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
            )
            ->whereNotIn('products.id', $recentlySoldProductIds)
            ->where('warehouse_totals.warehouse_stock', '>', 0)
            ->take(5)
            ->get(['products.*', 'warehouse_totals.warehouse_stock'])
            ->map(function ($product) {
                return [
                    'name' => $product->title,
                    'stock' => (int) $product->warehouse_stock,
                    'image' => $product->image,
                ];
            });

        $recentTransactions = $scopeTransactions(Transaction::with('cashier:id,name', 'customer:id,name'))
            ->latest()
            ->take(5)
            ->get()
            ->map(function ($transaction) {
                return [
                    'invoice' => $transaction->invoice,
                    'date' => Carbon::parse($transaction->created_at)->format('d M Y'),
                    'customer' => $transaction->customer?->name ?? '-',
                    'cashier' => $transaction->cashier?->name ?? '-',
                    'total' => (int) $transaction->grand_total,
                ];
            });

        $topCustomers = $scopeTransactions(Transaction::select('customer_id', DB::raw('COUNT(*) as orders'), DB::raw('COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as total'))
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id')))
            ->with('customer:id,name')
            ->whereNotNull('customer_id')
            ->groupBy('customer_id')
            ->orderByDesc('total')
            ->take(5)
            ->get()
            ->map(function ($row) {
                return [
                    'name' => $row->customer?->name ?? 'Pelanggan',
                    'orders' => (int) $row->orders,
                    'total' => (int) $row->total,
                ];
            });

        $topLocations = $scopeTransactions(Transaction::join('customers', 'transactions.customer_id', '=', 'customers.id'))
            ->select('customers.village_name', DB::raw('COUNT(*) as orders'))
            ->whereNotNull('customers.village_name')
            ->groupBy('customers.village_name')
            ->orderByDesc('orders')
            ->take(5)
            ->get()
            ->map(function ($row) {
                return [
                    'name' => $row->village_name ?? 'Lainnya',
                    'orders' => (int) $row->orders,
                ];
            });

        $activeShifts = CashierShift::query()
            ->with('user:id,name')
            ->open()
            ->whereIn('warehouse_id', $warehouseIds)
            ->latest('opened_at')
            ->take(5)
            ->get()
            ->map(function (CashierShift $shift) use ($cashierShiftService) {
                $summary = $cashierShiftService->calculateSummary($shift);

                return [
                    'id' => $shift->id,
                    'opened_at' => optional($shift->opened_at)?->toISOString(),
                    'opening_cash' => (int) $shift->opening_cash,
                    'expected_cash' => $summary['expected_cash'],
                    'transactions_count' => $summary['transactions_count'],
                    'cash_sales_total' => $summary['cash_sales_total'],
                    'user' => [
                        'id' => $shift->user?->id,
                        'name' => $shift->user?->name,
                    ],
                ];
            })
            ->values();

        // Grafik + rincian dana masuk per metode pembayaran: hanya untuk
        // pemegang permission-nya (manager & super-admin, bukan kasir).
        // Scope/periode sama dengan widget dashboard lain (gudang/outlet,
        // semua waktu) agar konsisten dengan Lokasi Terbanyak.
        $user = request()->user();
        $paymentMethodSummary = ($user->isSuperAdmin() || $user->can('dashboard-payment-methods-access'))
            ? $paymentMethodSummaryQuery->handle($warehouseIds, $includeLegacy)
            : null;

        return Inertia::render('Dashboard/Index', [
            'totalCategories' => $totalCategories,
            'totalProducts' => $totalProducts,
            'totalTransactions' => $totalTransactions,
            'totalCustomers' => $totalCustomers,
            'revenueTrend' => $revenueTrend,
            'totalRevenue' => (int) $totalRevenue,
            'totalProfit' => (int) $totalProfit,
            'averageOrder' => (int) round($averageOrder),
            'todayTransactions' => (int) $todayTransactions,
            'todaySales' => (int) $todaySales,
            'todayProfit' => (int) $todayProfit,
            'monthlyTarget' => (int) $monthlyTarget,
            'currentMonthSales' => (int) $currentMonthSales,
            'topProducts' => $topProducts,
            'lowStockProducts' => $lowStockProducts,
            'slowMovingProducts' => $slowMovingProducts,
            'recentTransactions' => $recentTransactions,
            'topCustomers' => $topCustomers,
            'topLocations' => $topLocations,
            'paymentMethodSummary' => $paymentMethodSummary,
            'activeShifts' => $activeShifts,
            'setupChecklist' => [
                'store_profile' => (bool) Setting::get('app_setup_completed'),
                'category' => Category::exists(),
                'product' => Product::exists(),
                'customer' => Customer::exists(),
                'transaction' => Transaction::exists(),
            ],
        ]);
    }
}
