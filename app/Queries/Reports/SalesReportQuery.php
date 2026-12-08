<?php

namespace App\Queries\Reports;

use App\Models\Profit;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Queries\Reports\Concerns\CompletedReturns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->selectRaw('transactions.*, COALESCE(ret.returned_total, 0) as returned_total, '.$this->revenueExpression().' as revenue_total')
            ->orderByDesc('created_at')
            ->get();

        return [
            'rows' => $rows,
            'productRows' => $this->productRows($filters, $warehouseIds)
                ->concat($this->adjustmentProfitRows($filters, $warehouseIds)),
            'summary' => $this->summary($filters, $warehouseIds),
        ];
    }

    /**
     * Baris produk terjual untuk sheet "Produk": satu baris per detail
     * transaksi, dengan filter/cakupan yang sama dengan halaman
     * laporan. Retur selesai di-net-kan per detail (draft diabaikan);
     * profit per baris memakai rumus margin Insights (harga jual -
     * alokasi diskon manual - HPP, dikurangi margin retur), konsisten
     * dengan total profit per transaksi di tabel profits. Perhatian:
     * alokasi diskon memakai `* 1.0` supaya pembagiannya desimal —
     * di SQLite int/int terpotong (4363) sedangkan di MySQL hasilnya
     * desimal (4363,64); tanpa ini alokasi berbeda antara tes dan
     * produksi.
     */
    protected function productRows(array $filters, Collection $warehouseIds): Collection
    {
        $transactionIds = $this->applyFilters(Transaction::query(), $filters, $warehouseIds)->select('id');

        return TransactionDetail::query()
            ->join('transactions as t', 't.id', '=', 'transaction_details.transaction_id')
            ->join('products as p', 'p.id', '=', 'transaction_details.product_id')
            ->leftJoin('customers as cust', 'cust.id', '=', 't.customer_id')
            ->leftJoin('users as cashier', 'cashier.id', '=', 't.cashier_id')
            ->leftJoinSub($this->completedReturnsByDetail(), 'ret', fn ($join) => $join->on('ret.transaction_detail_id', '=', 'transaction_details.id'))
            ->joinSub(
                $this->transactionTotalsSubquery(),
                'tx',
                fn ($join) => $join->on('tx.transaction_id', '=', 'transaction_details.transaction_id')
            )
            ->leftJoinSub($this->modifierCostSubquery(), 'modc', fn ($join) => $join->on('modc.transaction_detail_id', '=', 'transaction_details.id'))
            ->whereIn('transaction_details.transaction_id', $transactionIds)
            ->selectRaw('
                transaction_details.id as detail_id,
                t.invoice as invoice,
                t.created_at as created_at,
                cust.name as customer_name,
                cashier.name as cashier_name,
                p.title as product_title,
                transaction_details.qty as qty,
                transaction_details.price as total,
                COALESCE(ret.returned_total, 0) as returned_total,
                COALESCE(ret.qty_returned, 0) as qty_returned,
                '.$this->netLineProfitExpression('transaction_details').' as profit
            ')
            ->orderByDesc('t.created_at')
            ->orderBy('transaction_details.id')
            ->get();
    }

    /**
     * Baris profit non-produk (ongkir/kolom penambah masuk profit)
     * untuk sheet "Produk", agar jumlah Profit sheet sama dengan
     * total profit per transaksi di sheet Detail.
     */
    protected function adjustmentProfitRows(array $filters, Collection $warehouseIds): Collection
    {
        $transactionIds = $this->applyFilters(Transaction::query(), $filters, $warehouseIds)->select('id');

        return DB::table('profits')
            ->join('transactions as t', 't.id', '=', 'profits.transaction_id')
            ->leftJoin('customers as cust', 'cust.id', '=', 't.customer_id')
            ->leftJoin('users as cashier', 'cashier.id', '=', 't.cashier_id')
            ->where('profits.kind', 'adjustment')
            ->whereIn('profits.transaction_id', $transactionIds)
            ->selectRaw('
                profits.id as detail_id,
                t.invoice as invoice,
                t.created_at as created_at,
                cust.name as customer_name,
                cashier.name as cashier_name,
                \'Ongkir & kolom penambah (masuk profit)\' as product_title,
                0 as qty,
                profits.total as total,
                0 as returned_total,
                0 as qty_returned,
                profits.total as profit
            ')
            ->orderByDesc('t.created_at')
            ->get();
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
            ->leftJoinSub($this->revenueAdjustmentSubquery(), 'adj', fn ($join) => $join->on('adj.transaction_id', '=', 'transactions.id'))
            ->selectRaw('
                COUNT(*) as orders_count,
                COALESCE(SUM('.$this->revenueExpression().'), 0) - COALESCE(SUM(ret.returned_total), 0) as revenue_total'.',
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
