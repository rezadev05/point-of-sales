<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Definisi aliran keuangan pendapatan/profit.
 *
 * Pendapatan transaksi = grand_total
 *   - ongkir bila snapshot shipping_in_revenue = false
 *   - kolom penambah yang snapshot masuk_pendapatan = false
 *   + kolom pengurang yang snapshot masuk_pendapatan = false
 * Snapshot null (transaksi lama sebelum fitur ini) diperlakukan
 * sebagai perilaku lama: masuk pendapatan, ongkir tidak masuk profit.
 *
 * Grafik metode pembayaran dan laporan shift TIDAK memakai definisi
 * ini: keduanya tetap dari uang yang benar-benar diterima.
 */
class FinancialFlowService
{
    public const KEY_SHIPPING_IN_REVENUE = 'shipping_in_revenue';

    public const KEY_SHIPPING_IN_PROFIT = 'shipping_in_profit';

    /** @return array{in_revenue: bool, in_profit: bool} */
    public function shippingFlags(): array
    {
        return [
            'in_revenue' => Setting::getBool(self::KEY_SHIPPING_IN_REVENUE, true),
            'in_profit' => Setting::getBool(self::KEY_SHIPPING_IN_PROFIT, false),
        ];
    }

    public function updateShippingFlags(bool $inRevenue, bool $inProfit): void
    {
        Setting::setMany([
            self::KEY_SHIPPING_IN_REVENUE => [
                'value' => $inRevenue ? '1' : '0',
                'description' => 'Ongkir masuk pendapatan laporan',
            ],
            self::KEY_SHIPPING_IN_PROFIT => [
                'value' => $inProfit ? '1' : '0',
                'description' => 'Ongkir masuk profit laporan',
            ],
        ]);
    }

    /**
     * Subquery penyesuaian pendapatan per transaksi dari snapshot
     * kolom kustom. Gabungkan dengan alias `adj`, lalu pakai
     * revenueExpression() di selectRaw.
     */
    public function revenueAdjustmentSubquery()
    {
        return DB::table('transaction_adjustments')
            ->selectRaw(
                'transaction_id, COALESCE(SUM(CASE WHEN COALESCE(masuk_pendapatan, 1) = 0 '
                ."THEN (CASE WHEN field_type = 'add' THEN -amount ELSE amount END) ELSE 0 END), 0) as revenue_adjustment"
            )
            ->groupBy('transaction_id');
    }

    /** Ekspresi SQL pendapatan satu transaksi (butuh join alias adj). */
    public function revenueExpression(string $alias = 'transactions'): string
    {
        return "({$alias}.grand_total"
            ." - CASE WHEN COALESCE({$alias}.shipping_in_revenue, 1) = 0 THEN COALESCE({$alias}.shipping_cost, 0) ELSE 0 END"
            .' + COALESCE(adj.revenue_adjustment, 0))';
    }

    /** Pendapatan satu transaksi (PHP), konsisten dengan ekspresi SQL. */
    public function transactionRevenue(Transaction $transaction): int
    {
        $revenue = (int) $transaction->grand_total;

        if ($transaction->shipping_in_revenue === false) {
            $revenue -= (int) ($transaction->shipping_cost ?? 0);
        }

        foreach ($transaction->adjustments as $adjustment) {
            if ($adjustment->masuk_pendapatan === false) {
                $revenue += $adjustment->field_type === 'add'
                    ? -(int) $adjustment->amount
                    : (int) $adjustment->amount;
            }
        }

        return $revenue;
    }

    /**
     * Total potongan yang mengurangi profit: diskon manual + voucher
     * + poin loyalitas + kolom pengurang yang masuk profit.
     * Snapshot masuk_profit null pada kolom pengurang (transaksi lama)
     * dianggap masuk profit agar hitung ulang membuat laporan akurat;
     * pada kolom penambah null dianggap tidak masuk profit (lama).
     */
    public function profitDiscountTotal(Transaction $transaction): int
    {
        $customReducing = 0;

        foreach ($transaction->adjustments as $adjustment) {
            if ($adjustment->field_type === 'subtract' && $adjustment->masuk_profit !== false) {
                $customReducing += (int) $adjustment->amount;
            }
        }

        return (int) $transaction->discount
            + (int) ($transaction->customer_voucher_discount ?? 0)
            + (int) ($transaction->loyalty_discount_total ?? 0)
            + $customReducing;
    }

    /**
     * Profit non-produk: ongkir yang masuk profit + kolom penambah
     * yang masuk profit. Direpresentasikan sebagai satu baris
     * profits kind=adjustment per transaksi.
     */
    public function additiveProfitTotal(Transaction $transaction): int
    {
        $total = $transaction->shipping_in_profit === true
            ? (int) ($transaction->shipping_cost ?? 0)
            : 0;

        foreach ($transaction->adjustments as $adjustment) {
            if ($adjustment->field_type === 'add' && $adjustment->masuk_profit === true) {
                $total += (int) $adjustment->amount;
            }
        }

        return $total;
    }
}
