<?php

namespace App\Queries\Dashboard;

use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Queries\Reports\Concerns\CompletedReturns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan dana masuk per metode pembayaran untuk dashboard dan
 * halaman Insights.
 *
 * Scope sama dengan widget dashboard lain (mis. Lokasi Terbanyak):
 * gudang yang bisa diakses user / outlet aktif, tanpa filter periode
 * (semua waktu), transaksi lama tanpa warehouse_id ikut bila hanya ada
 * satu outlet aktif.
 *
 * Bila $filters diberikan (halaman Insights), data mengikuti filter
 * aktif yang sama dengan bagian Insights lain: rentang tanggal,
 * kasir, pelanggan, dan kategori — semuanya diterapkan pada transaksi
 * asalnya, sama seperti AppliesTransactionFilters (filter kategori
 * memilih transaksi yang memuat produk kategori itu, nominalnya tetap
 * grand_total/tender transaksi tersebut).
 *
 * Klasifikasi:
 * - Hanya dana yang benar-benar terbayar yang dihitung.
 * - Transaksi tanpa baris tender: payment_method transaksi, nominal
 *   grand_total, status harus paid.
 * - Transaksi dengan tender (termasuk split): tiap tender paid dihitung
 *   ke metodenya sendiri sebesar tender.amount (bukan cash_received,
 *   karena kembalian bukan dana masuk).
 * - Piutang (pay_later/unpaid) dan pembayaran pending/failed tidak
 *   dihitung: dananya belum masuk.
 * - Retur penjualan yang sudah selesai mengurangi metode asal secara
 *   proporsional terhadap komponen terbayar transaksi tersebut,
 *   konsisten dengan pendapatan neto dashboard. Retur draft diabaikan.
 *   Dengan filter tanggal, retur selesai mengurangi transaksi asalnya
 *   bila transaksi itu lolos filter, kapan pun retur diselesaikan —
 *   sama seperti pendapatan neto Insights (summary/salesByHour/
 *   salesByDay) yang menempelkan retur ke transaksi asalnya, bukan ke
 *   tanggal retur.
 */
class PaymentMethodSummaryQuery
{
    use CompletedReturns;

    /** Urutan sesuai permintaan: Tunai, Transfer Bank, QRIS, Xendit, Midtrans. */
    private const METHODS = [
        TransactionTender::METHOD_CASH => 'Tunai',
        TransactionTender::METHOD_BANK_TRANSFER => 'Transfer Bank',
        TransactionTender::METHOD_QRIS => 'QRIS',
        TransactionTender::METHOD_XENDIT => 'Xendit',
        TransactionTender::METHOD_MIDTRANS => 'Midtrans',
    ];

    /**
     * @param  Collection<int, int>|array<int, int>  $warehouseIds
     * @param  array{start_date?: ?string, end_date?: ?string, cashier_id?: mixed, customer_id?: mixed, category_id?: mixed}  $filters
     *                                                                                                                                  Filter Insights (opsional); kosong = perilaku dashboard (semua waktu).
     * @return array<int, array{method: string, label: string, total: int, percentage: float}>
     */
    public function handle(Collection|array $warehouseIds, bool $includeLegacy, array $filters = []): array
    {
        $warehouseIds = collect($warehouseIds)->map(fn ($id) => (int) $id)->all();
        $methods = array_keys(self::METHODS);
        $totals = array_fill_keys($methods, 0.0);

        $scope = function ($query, string $column = 'transactions.warehouse_id') use ($warehouseIds, $includeLegacy) {
            return $query->where(function ($q) use ($warehouseIds, $includeLegacy, $column) {
                $q->whereIn($column, $warehouseIds);
                if ($includeLegacy) {
                    $q->orWhereNull($column);
                }
            });
        };

        // Transaksi non-tender yang sudah terbayar.
        $nonTender = $this->applyFilters($scope(Transaction::query()), $filters)
            ->where('transactions.payment_status', 'paid')
            ->whereIn('transactions.payment_method', $methods)
            ->whereDoesntHave('tenders')
            ->groupBy('transactions.payment_method')
            ->selectRaw('transactions.payment_method as method, COALESCE(SUM(transactions.grand_total), 0) as total')
            ->get();

        foreach ($nonTender as $row) {
            $totals[$row->method] += (float) $row->total;
        }

        // Tender terbayar (split maupun tender tunggal): per metode tender.
        $tenders = TransactionTender::query()
            ->join('transactions', 'transactions.id', '=', 'transaction_tenders.transaction_id')
            ->tap(fn ($query) => $scope($query))
            ->tap(fn ($query) => $this->applyFilters($query, $filters))
            ->where('transaction_tenders.payment_status', TransactionTender::STATUS_PAID)
            ->whereIn('transaction_tenders.method', $methods)
            ->groupBy('transaction_tenders.method')
            ->selectRaw('transaction_tenders.method as method, COALESCE(SUM(transaction_tenders.amount), 0) as total')
            ->get();

        foreach ($tenders as $row) {
            $totals[$row->method] += (float) $row->total;
        }

        // Retur selesai mengurangi metode asal secara proporsional.
        $returnedTransactions = $this->applyFilters($scope(Transaction::query()), $filters)
            ->joinSub($this->completedReturnsByTransaction(), 'ret', fn ($join) => $join->on('ret.transaction_id', '=', 'transactions.id'))
            ->where('ret.returned_total', '>', 0)
            ->with(['tenders' => fn ($query) => $query->where('payment_status', TransactionTender::STATUS_PAID)])
            ->get(['transactions.id', 'transactions.payment_method', 'transactions.payment_status', 'transactions.grand_total', 'ret.returned_total']);

        foreach ($returnedTransactions as $transaction) {
            $components = [];

            if ($transaction->tenders->isNotEmpty()) {
                foreach ($transaction->tenders as $tender) {
                    if (array_key_exists($tender->method, $totals)) {
                        $components[$tender->method] = ($components[$tender->method] ?? 0) + (float) $tender->amount;
                    }
                }
            } elseif ($transaction->payment_status?->value === 'paid' && array_key_exists($transaction->payment_method, $totals)) {
                $components[$transaction->payment_method] = (float) $transaction->grand_total;
            }

            $componentTotal = array_sum($components);
            if ($componentTotal <= 0) {
                continue;
            }

            // Jangan kurangi melebihi dana terbayar transaksi ini.
            $deduction = min((float) $transaction->returned_total, $componentTotal);

            foreach ($components as $method => $amount) {
                $totals[$method] -= $deduction * ($amount / $componentTotal);
            }
        }

        $grandTotal = array_sum($totals);

        return collect(self::METHODS)
            ->map(fn (string $label, string $method) => [
                'method' => $method,
                'label' => $label,
                'total' => (int) round($totals[$method]),
                'percentage' => $grandTotal > 0
                    ? round($totals[$method] / $grandTotal * 100, 2)
                    : 0.0,
            ])
            ->values()
            ->all();
    }

    /**
     * Filter Insights pada transaksi asal. Semua kolom dikualifikasi
     * `transactions.` agar bisa dipakai juga pada query tender yang
     * men-join tabel transactions. Kategori memakai EXISTS (bukan
     * whereHas) karena model tender tidak punya relasi details.
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['cashier_id'] ?? null, fn (Builder $q, $cashierId) => $q->where('transactions.cashier_id', $cashierId))
            ->when($filters['customer_id'] ?? null, fn (Builder $q, $customerId) => $q->where('transactions.customer_id', $customerId))
            ->when($filters['start_date'] ?? null, fn (Builder $q, $startDate) => $q->whereDate('transactions.created_at', '>=', $startDate))
            ->when($filters['end_date'] ?? null, fn (Builder $q, $endDate) => $q->whereDate('transactions.created_at', '<=', $endDate))
            ->when($filters['category_id'] ?? null, fn (Builder $q, $categoryId) => $q->whereExists(
                DB::table('transaction_details')
                    ->join('products', 'products.id', '=', 'transaction_details.product_id')
                    ->whereColumn('transaction_details.transaction_id', 'transactions.id')
                    ->where('products.category_id', $categoryId)
                    ->select(DB::raw(1))
            ));
    }
}
