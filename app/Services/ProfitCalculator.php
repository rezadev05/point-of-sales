<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionDetail;

/**
 * Rumus profit terpusat, dipakai checkout POS, settlement dine-in,
 * pembalikan retur, dan perintah hitung ulang profit.
 *
 * Profit baris = harga baris (setelah promo: harga satuan produk
 * x qty produk + delta modifier x qty modifier total per baris)
 *   - alokasi proporsional seluruh potongan yang mengurangi profit
 *   - modal produk x qty
 *   - modal modifier x qty modifier total per baris
 *
 * Profit tidak di-clamp: potongan yang melebihi margin menghasilkan
 * profit negatif, itu angka yang jujur.
 */
class ProfitCalculator
{
    /**
     * Alokasi proporsional berjumlah tepat $total (pembulatan
     * kumulatif, bukan round per baris yang bisa selisih).
     *
     * @param  array<int, int|float>  $weights
     * @return array<int, int>
     */
    public function allocate(int $total, array $weights): array
    {
        $weightTotal = array_sum($weights);

        if ($total === 0 || $weightTotal <= 0) {
            return array_map(fn () => 0, $weights);
        }

        $allocations = [];
        $cumulativeWeight = 0.0;
        $cumulativeAllocated = 0;

        foreach ($weights as $index => $weight) {
            $cumulativeWeight += (float) $weight;
            $target = (int) round($total * $cumulativeWeight / $weightTotal);
            $allocations[$index] = $target - $cumulativeAllocated;
            $cumulativeAllocated = $target;
        }

        return $allocations;
    }

    /**
     * Profit per baris.
     *
     * @param  array<int, array{line_total:int, product_cost:int|float, modifier_cost:int|float}>  $lines
     * @return array<int, int> sejajar dengan $lines
     */
    public function lineProfits(array $lines, int $profitDiscountTotal): array
    {
        $allocations = $this->allocate(
            $profitDiscountTotal,
            array_map(fn (array $line) => max(0, (int) $line['line_total']), $lines)
        );

        $profits = [];

        foreach ($lines as $index => $line) {
            $profits[$index] = (int) round(
                (int) $line['line_total']
                - $allocations[$index]
                - (float) $line['product_cost']
                - (float) ($line['modifier_cost'] ?? 0)
            );
        }

        return $profits;
    }

    /**
     * Komponen profit baris dari detail transaksi tersimpan
     * (untuk retur & hitung ulang). Modal produk memakai snapshot
     * unit_cost bila ada, selain itu buy_price produk saat ini.
     *
     * @return array{line_total:int, product_cost:float, modifier_cost:int}
     */
    public function lineComponents(TransactionDetail $detail): array
    {
        $qty = max(1, (int) $detail->qty);
        $unitCost = $detail->unit_cost !== null
            ? (float) $detail->unit_cost
            : (float) ($detail->product?->buy_price ?? 0) * (float) ($detail->conversion_factor ?? 1);

        // Modal modifier total per baris, tidak dikali qty produk.
        $modifierCost = 0;
        foreach ($detail->modifiers as $modifier) {
            $modifierCost += (int) ($modifier->cost_delta ?? 0) * max(1, (int) ($modifier->qty ?? 1));
        }

        return [
            'line_total' => (int) $detail->price,
            'product_cost' => $unitCost * $qty,
            'modifier_cost' => $modifierCost,
        ];
    }

    /**
     * Profit seluruh baris transaksi tersimpan, sejajar urutan
     * $transaction->details (harus sudah dimuat dengan modifiers).
     *
     * @return array<int, int> key = transaction_detail_id
     */
    public function transactionLineProfits(Transaction $transaction, FinancialFlowService $flow): array
    {
        $details = $transaction->details->values();
        $lines = $details->map(fn (TransactionDetail $detail) => $this->lineComponents($detail))->all();
        $profits = $this->lineProfits($lines, $flow->profitDiscountTotal($transaction));

        $byDetailId = [];
        foreach ($details as $index => $detail) {
            $byDetailId[$detail->id] = $profits[$index];
        }

        return $byDetailId;
    }

    /**
     * Pembalikan profit retur: porsi kumulatif profit baris sesuai
     * qty yang diretur, sehingga retur bertahap berjumlah tepat
     * profit baris dan retur penuh membalik seluruhnya.
     */
    public function returnReversal(int $lineProfit, int $qtyBought, int $qtyReturnedBefore, int $qtyReturn): int
    {
        $qtyBought = max(1, $qtyBought);
        $cumulative = fn (int $returned) => (int) round($lineProfit * min($returned, $qtyBought) / $qtyBought);

        return $cumulative($qtyReturnedBefore + $qtyReturn) - $cumulative($qtyReturnedBefore);
    }
}
