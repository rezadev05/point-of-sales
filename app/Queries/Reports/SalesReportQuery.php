<?php

namespace App\Queries\Reports;

use App\Models\Profit;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Queries\Reports\Concerns\CompletedReturns;
use Illuminate\Support\Collection;

class SalesReportQuery
{
    use CompletedReturns;

    public function reportData(array $filters, Collection $warehouseIds): array
    {
        $baseListQuery = $this->applyFilters(
            Transaction::query()
                ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
                ->withSum('details as total_items', 'qty')
                ->withSum('profits as total_profit', 'total'),
            $filters,
            $warehouseIds
        )->orderByDesc('created_at');

        $transactions = (clone $baseListQuery)
            ->paginate(10)
            ->withQueryString();

        return [
            'transactions' => $transactions,
            'summary' => $this->summary($filters, $warehouseIds),
        ];
    }

    /**
     * Data untuk export Excel: semua baris transaksi (tanpa paginasi)
     * dengan nilai retur per transaksi, plus ringkasan yang sama dengan
     * yang tampil di halaman (pendapatan sudah neto dari retur selesai).
     */
    public function exportData(array $filters, Collection $warehouseIds): array
    {
        $rows = $this->applyFilters(
            Transaction::query()
                ->with(['cashier:id,name', 'customer:id,name', 'warehouse:id,code,name'])
                ->withSum('details as total_items', 'qty')
                ->withSum('profits as total_profit', 'total'),
            $filters,
            $warehouseIds
        )
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->selectRaw('transactions.*, COALESCE(ret.returned_total, 0) as returned_total')
            ->orderByDesc('created_at')
            ->get();

        return [
            'rows' => $rows,
            'summary' => $this->summary($filters, $warehouseIds),
        ];
    }

    /**
     * Ringkasan agregat. Pendapatan dan item terjual sudah neto dari
     * retur penjualan yang sudah selesai; retur draft tidak dihitung.
     */
    public function summary(array $filters, Collection $warehouseIds): array
    {
        $aggregateQuery = $this->applyFilters(Transaction::query(), $filters, $warehouseIds);

        $totals = (clone $aggregateQuery)
            ->leftJoinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->selectRaw('
                COUNT(*) as orders_count,
                COALESCE(SUM(transactions.grand_total), 0) - COALESCE(SUM(ret.returned_total), 0) as revenue_total,
                COALESCE(SUM(discount), 0) as discount_total
            ')
            ->first();

        $itemsSold = (int) TransactionDetail::query()
            ->from('transaction_details as td')
            ->leftJoinSub($this->completedReturnsByDetail(), 'ret', fn ($join) => $join->on('ret.transaction_detail_id', '=', 'td.id'))
            ->whereIn('td.transaction_id', (clone $aggregateQuery)->select('id'))
            ->selectRaw('COALESCE(SUM(td.qty), 0) - COALESCE(SUM(ret.qty_returned), 0) as net_qty')
            ->value('net_qty');

        $profitTotal = Profit::whereIn('transaction_id', (clone $aggregateQuery)->select('id'))->sum('total');

        return [
            'orders_count' => (int) ($totals->orders_count ?? 0),
            'revenue_total' => (int) ($totals->revenue_total ?? 0),
            'discount_total' => (int) ($totals->discount_total ?? 0),
            'items_sold' => (int) $itemsSold,
            'profit_total' => (int) $profitTotal,
            'average_order' => ($totals->orders_count ?? 0) > 0
                ? (int) round($totals->revenue_total / $totals->orders_count)
                : 0,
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
