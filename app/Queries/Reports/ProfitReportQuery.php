<?php

namespace App\Queries\Reports;

use App\Models\Profit;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Queries\Reports\Concerns\CompletedReturns;
use Illuminate\Support\Collection;

class ProfitReportQuery
{
    use CompletedReturns;

    public function reportData(array $filters, Collection $warehouseIds): array
    {
        // Query agregat WAJIB bersih dari withSum/order/eager-load
        // query daftar: mencampur `transactions.*` + SUM(...) tanpa
        // GROUP BY ditolak MySQL strict (ONLY_FULL_GROUP_BY, error
        // 1055) walau SQLite di tes menerimanya — itu penyebab
        // dashboard/reports/profits error 500 di MySQL.
        $filtered = fn () => $this->applyFilters(Transaction::query(), $filters, $warehouseIds);

        $transactions = $filtered()
            ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
            ->withSum('profits as total_profit', 'total')
            ->withSum('details as total_items', 'qty')
            ->orderByDesc('created_at')
            ->paginate(10)
            ->withQueryString();

        $profitTotal = Profit::whereIn('transaction_id', $filtered()->select('id'))->sum('total');

        // Pendapatan sama definisinya dengan laporan lain: snapshot
        // aliran keuangan, neto retur selesai.
        $revenueTotal = $filtered()
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->selectRaw('COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as total')
            ->value('total');

        $ordersCount = $filtered()->count();

        $itemsSold = TransactionDetail::whereIn('transaction_id', $filtered()->select('id'))->sum('qty');

        // Transaksi terbaik = profit terbesar (sebelumnya order
        // created_at dari query daftar membuat yang terpilih
        // transaksi terbaru, bukan profit terbesar).
        $bestTransaction = $filtered()
            ->withSum('profits as total_profit', 'total')
            ->orderByDesc('total_profit')
            ->orderByDesc('created_at')
            ->first();

        return [
            'transactions' => $transactions,
            'summary' => [
                'profit_total' => (int) $profitTotal,
                'revenue_total' => (int) $revenueTotal,
                'orders_count' => (int) $ordersCount,
                'items_sold' => (int) $itemsSold,
                'average_profit' => $ordersCount > 0 ? (int) round($profitTotal / $ordersCount) : 0,
                'margin' => $revenueTotal > 0 ? round(($profitTotal / $revenueTotal) * 100, 2) : 0,
                'best_invoice' => $bestTransaction?->invoice,
                'best_profit' => (int) ($bestTransaction?->total_profit ?? 0),
            ],
        ];
    }

    protected function applyFilters($query, array $filters, Collection $warehouseIds)
    {
        return $query->when($warehouseIds !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
            ->when($filters['invoice'] ?? null, fn ($q, $invoice) => $q->where('invoice', 'like', '%'.$invoice.'%'))
            ->when($filters['cashier_id'] ?? null, fn ($q, $cashier) => $q->where('cashier_id', $cashier))
            ->when($filters['customer_id'] ?? null, fn ($q, $customer) => $q->where('customer_id', $customer))
            ->createdBetween($filters['start_date'] ?? null, $filters['end_date'] ?? null)
            ->forWarehouse($filters['warehouse_id'] ?? null);
    }
}
