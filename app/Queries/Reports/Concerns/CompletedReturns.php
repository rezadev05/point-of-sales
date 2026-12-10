<?php

namespace App\Queries\Reports\Concerns;

use App\Enums\SalesReturnStatus;
use App\Services\FinancialFlowService;
use Illuminate\Support\Facades\DB;

/**
 * Subquery retur penjualan yang sudah selesai, untuk mengeluarkan
 * nilai retur dari pendapatan. Retur yang masih draft tidak dihitung.
 * Nilai retur diatribusikan ke transaksi asal (bukan tanggal retur),
 * sama seperti pembalikan keuntungan lewat tabel profits.
 * Nilai retur adalah subtotal tersimpan per item retur: komponen
 * produk + modifier yang dipilih + porsi PPN exclusive. Retur lama
 * subtotalnya proporsional total baris, jadi hasilnya sama seperti
 * rumus qty_return * (price / qty) sebelumnya.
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
            ->selectRaw('sales_returns.transaction_id, COALESCE(SUM(sri.subtotal), 0) as returned_total')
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
            ->selectRaw('sri.transaction_detail_id, COALESCE(SUM(sri.subtotal), 0) as returned_total, COALESCE(SUM(sri.qty_return), 0) as qty_returned, COALESCE(SUM(sri.profit_reversal), 0) as profit_returned, COALESCE(SUM(CASE WHEN sri.profit_reversal IS NULL THEN sri.qty_return ELSE 0 END), 0) as legacy_qty_returned')
            ->groupBy('sri.transaction_detail_id');
    }

    /** Subquery penyesuaian pendapatan snapshot kolom kustom (alias adj). */
    protected function revenueAdjustmentSubquery()
    {
        return app(FinancialFlowService::class)->revenueAdjustmentSubquery();
    }

    /** Ekspresi SQL pendapatan transaksi; query wajib join alias adj. */
    protected function revenueExpression(string $alias = 'transactions'): string
    {
        return app(FinancialFlowService::class)->revenueExpression($alias);
    }

    /**
     * Agregat per transaksi untuk alokasi potongan profit:
     * subtotal baris + total potongan yang mengurangi profit
     * (manual + voucher + loyalitas + kolom pengurang masuk profit).
     */
    protected function transactionTotalsSubquery()
    {
        return DB::table('transaction_details as td2')
            ->join('transactions as t2', 't2.id', '=', 'td2.transaction_id')
            ->leftJoinSub(
                DB::table('transaction_adjustments')
                    ->where('field_type', 'subtract')
                    ->whereRaw('COALESCE(masuk_profit, 1) = 1')
                    ->selectRaw('transaction_id, COALESCE(SUM(amount), 0) as amount')
                    ->groupBy('transaction_id'),
                'adj_red',
                fn ($join) => $join->on('adj_red.transaction_id', '=', 't2.id')
            )
            ->selectRaw(
                'td2.transaction_id, SUM(td2.price) as subtotal_after_promo, '
                .'(COALESCE(t2.discount, 0) + COALESCE(t2.customer_voucher_discount, 0) '
                .'+ COALESCE(t2.loyalty_discount_total, 0) + COALESCE(adj_red.amount, 0)) as discount_profit_total'
            )
            ->groupBy('td2.transaction_id', 't2.discount', 't2.customer_voucher_discount', 't2.loyalty_discount_total', 'adj_red.amount');
    }

    /** Modal modifier total per baris per detail (alias modc). */
    protected function modifierCostSubquery()
    {
        return DB::table('transaction_detail_modifiers')
            ->selectRaw('transaction_detail_id, COALESCE(SUM(COALESCE(cost_delta, 0) * COALESCE(qty, 1)), 0) as modifier_cost_total')
            ->groupBy('transaction_detail_id');
    }

    /**
     * Rumus profit baris SQL, sama dengan ProfitCalculator:
     * harga baris - porsi PPN inclusive (snapshot detail; detail
     * lama tanpa snapshot tidak dikurang di SQL, profit:recalculate
     * yang memperbaikinya dari tarif produk saat ini)
     * - alokasi seluruh potongan - modal produk
     * - modal modifier. Butuh join tx (transactionTotalsSubquery)
     * dan modc (modifierCostSubquery), alias td/t/p.
     */
    protected function lineProfitExpression(string $detail = 'td', string $product = 'p'): string
    {
        return "({$detail}.price"
            ." - CASE WHEN {$detail}.tax_type = 'inclusive' THEN COALESCE({$detail}.tax_amount, 0) ELSE 0 END"
            ." - ROUND((tx.discount_profit_total * {$detail}.price * 1.0) / NULLIF(tx.subtotal_after_promo, 0))"
            ." - COALESCE({$detail}.unit_cost, {$product}.buy_price * COALESCE({$detail}.conversion_factor, 1)) * {$detail}.qty"
            .' - COALESCE(modc.modifier_cost_total, 0))';
    }

    /**
     * Profit baris neto retur selesai (butuh join ret per detail).
     * Retur baru membalik profit komponen produk + modifier terpilih
     * (profit_reversal tersimpan); retur lama tanpa nilai itu tetap
     * proporsional qty produk seperti sebelumnya.
     */
    protected function netLineProfitExpression(string $detail = 'td', string $product = 'p'): string
    {
        $lineProfit = $this->lineProfitExpression($detail, $product);

        return "({$lineProfit}"
            .' - COALESCE(ret.profit_returned, 0)'
            ." - ROUND({$lineProfit} * COALESCE(ret.legacy_qty_returned, 0) * 1.0 / NULLIF({$detail}.qty, 0)))";
    }
}
