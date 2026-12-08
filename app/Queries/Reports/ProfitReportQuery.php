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
        $baseQuery = $this->applyFilters(
            Transaction::query()
                ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
                ->withSum('profits as total_profit', 'total')
                ->withSum('details as total_items', 'qty'),
            $filters,
            $warehouseIds
        )->orderByDesc('created_at');

        $transactions = (clone $baseQuery)
            ->paginate(10)
            ->withQueryString();

        $profitTotal = Profit::whereIn('transaction_id', (clone $baseQuery)->select('id'))->sum('total');

        // Pendapatan sama definisinya dengan laporan lain: snapshot
        // aliran keuangan, neto retur selesai.
        $revenueTotal = (clone $baseQuery)
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->selectRaw('COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as total')
            ->value('total');

        $ordersCount = (clone $baseQuery)->count();

        $itemsSold = TransactionDetail::whereIn('transaction_id', (clone $baseQuery)->select('id'))->sum('qty');

        $bestTransaction = (clone $baseQuery)->orderByDesc('total_profit')->first();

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
