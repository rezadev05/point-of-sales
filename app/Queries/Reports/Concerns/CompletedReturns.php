<?php

namespace App\Queries\Reports\Concerns;

use App\Enums\SalesReturnStatus;
use Illuminate\Support\Facades\DB;

/**
 * Subquery retur penjualan yang sudah selesai, untuk mengeluarkan
 * nilai retur dari pendapatan. Retur yang masih draft tidak dihitung.
 * Nilai retur diatribusikan ke transaksi asal (bukan tanggal retur),
 * sama seperti pembalikan keuntungan lewat tabel profits.
 * transaction_details.price adalah total line, jadi nilai per detail
 * adalah qty_return * (price / qty).
 */
trait CompletedReturns
{
    /**
     * Total nilai retur yang sudah selesai per transaksi.
     */
    protected function completedReturnsByTransaction()
    {
        return DB::table('sales_returns')
            ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sales_returns.id')
            ->join('transaction_details as rtd', 'rtd.id', '=', 'sri.transaction_detail_id')
            ->where('sales_returns.status', SalesReturnStatus::Completed->value)
            ->selectRaw('sales_returns.transaction_id, COALESCE(SUM(sri.qty_return * (rtd.price * 1.0 / NULLIF(rtd.qty, 0))), 0) as returned_total')
            ->groupBy('sales_returns.transaction_id');
    }

    /**
     * Total nilai dan qty retur yang sudah selesai per transaction_detail.
     */
    protected function completedReturnsByDetail()
    {
        return DB::table('sales_returns')
            ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sales_returns.id')
            ->join('transaction_details as rtd', 'rtd.id', '=', 'sri.transaction_detail_id')
            ->where('sales_returns.status', SalesReturnStatus::Completed->value)
            ->selectRaw('sri.transaction_detail_id, COALESCE(SUM(sri.qty_return * (rtd.price * 1.0 / NULLIF(rtd.qty, 0))), 0) as returned_total, COALESCE(SUM(sri.qty_return), 0) as qty_returned')
            ->groupBy('sri.transaction_detail_id');
    }
}
