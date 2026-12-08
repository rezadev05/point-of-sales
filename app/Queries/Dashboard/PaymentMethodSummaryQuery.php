<?php

namespace App\Queries\Dashboard;

use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Queries\Reports\Concerns\CompletedReturns;
use Illuminate\Support\Collection;

/**
 * Ringkasan dana masuk per metode pembayaran untuk dashboard.
 *
 * Scope sama dengan widget dashboard lain (mis. Lokasi Terbanyak):
 * gudang yang bisa diakses user / outlet aktif, tanpa filter periode
 * (semua waktu), transaksi lama tanpa warehouse_id ikut bila hanya ada
 * satu outlet aktif.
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
     * @return array<int, array{method: string, label: string, total: int, percentage: float}>
     */
    public function handle(Collection|array $warehouseIds, bool $includeLegacy): array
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
        $nonTender = $scope(Transaction::query())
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
            ->where('transaction_tenders.payment_status', TransactionTender::STATUS_PAID)
            ->whereIn('transaction_tenders.method', $methods)
            ->groupBy('transaction_tenders.method')
            ->selectRaw('transaction_tenders.method as method, COALESCE(SUM(transaction_tenders.amount), 0) as total')
            ->get();

        foreach ($tenders as $row) {
            $totals[$row->method] += (float) $row->total;
        }

        // Retur selesai mengurangi metode asal secara proporsional.
        $returnedTransactions = $scope(Transaction::query())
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
}
