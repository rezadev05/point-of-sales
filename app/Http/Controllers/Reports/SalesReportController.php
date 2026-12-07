<?php

namespace App\Http\Controllers\Reports;

use App\Exports\SalesReportExport;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Queries\Reports\SalesReportQuery;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class SalesReportController extends Controller
{
    public function __construct(
        private readonly SalesReportQuery $salesReportQuery,
    ) {}

    public function index(Request $request, OutletAccessService $outletAccessService)
    {
        return Inertia::render('Dashboard/Reports/Sales', $this->reportData($request, $outletAccessService));
    }

    public function reportData(Request $request, OutletAccessService $outletAccessService): array
    {
        [$filters, $warehouseIds] = $this->resolveScope($request, $outletAccessService);

        $report = $this->salesReportQuery->reportData($filters, $warehouseIds);

        return [
            'transactions' => $report['transactions'],
            'summary' => $report['summary'],
            'filters' => $filters,
            'cashiers' => User::select('id', 'name')->orderBy('name')->get(),
            'customers' => Customer::select('id', 'name')->orderBy('name')->get(),
            'warehouses' => $outletAccessService->warehousesFor($request->user()),
        ];
    }

    /**
     * Unduh Laporan Penjualan sebagai .xlsx. Filter yang dipakai sama
     * persis dengan halaman (periode, invoice, kasir, pelanggan,
     * gudang); tanpa filter berarti semua transaksi yang boleh dilihat.
     */
    public function export(Request $request, OutletAccessService $outletAccessService)
    {
        [$filters, $warehouseIds] = $this->resolveScope($request, $outletAccessService);

        $exportData = $this->salesReportQuery->exportData($filters, $warehouseIds);

        return Excel::download(
            new SalesReportExport($exportData, $this->periodLabel($filters)),
            $this->fileName($filters),
        );
    }

    /**
     * Filter + cakupan gudang yang sama untuk halaman dan export,
     * supaya isi file = isi yang terlihat di layar.
     *
     * @return array{0: array, 1: Collection}
     */
    protected function resolveScope(Request $request, OutletAccessService $outletAccessService): array
    {
        $warehouseIds = $outletAccessService->warehousesFor($request->user())->pluck('id');
        $activeOutlet = $outletAccessService->activeOutlet($request);
        if ($activeOutlet) {
            $warehouseIds = $outletAccessService->warehousesFor($request->user())
                ->where('outlet_id', $activeOutlet->id)
                ->pluck('id');
        }
        $filters = [
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'invoice' => $request->input('invoice'),
            'cashier_id' => $request->input('cashier_id'),
            'customer_id' => $request->input('customer_id'),
            'warehouse_id' => $warehouseIds->contains((int) $request->input('warehouse_id')) ? $request->input('warehouse_id') : null,
        ];

        return [$filters, $warehouseIds];
    }

    protected function periodLabel(array $filters): string
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        if ($start && $end) {
            return $start.' s.d. '.$end;
        }

        if ($start) {
            return 'Mulai '.$start;
        }

        if ($end) {
            return 'Sampai '.$end;
        }

        return 'Semua periode';
    }

    protected function fileName(array $filters): string
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $period = $start && $end
            ? $start.'_sd_'.$end
            : ($start ? 'mulai_'.$start : ($end ? 'sampai_'.$end : 'semua'));

        return 'laporan-penjualan-'.$period.'-'.now()->format('Ymd').'.xlsx';
    }
}
