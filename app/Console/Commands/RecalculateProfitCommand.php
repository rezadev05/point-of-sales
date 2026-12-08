<?php

namespace App\Console\Commands;

use App\Enums\SalesReturnStatus;
use App\Models\Profit;
use App\Models\Transaction;
use App\Services\FinancialFlowService;
use App\Services\ProfitCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hitung ulang profit transaksi lama dengan rumus akurasi keuangan:
 * alokasi seluruh potongan, modal modifier, dan profit penyesuaian
 * (ongkir/kolom penambah masuk profit) dari snapshot yang ada.
 *
 * Default dry-run: hanya menampilkan selisih, tidak menulis.
 * Tulis hanya dengan --fix. Baris profits transaksi ditulis ulang
 * (line per detail + adjustment + pembalikan retur selesai),
 * sehingga totalnya konsisten dengan laporan.
 */
class RecalculateProfitCommand extends Command
{
    protected $signature = 'profit:recalculate
        {--fix : Tulis hasil hitung ulang ke tabel profits (tanpa flag ini hanya dry-run)}
        {--from= : Hanya transaksi sejak tanggal ini (YYYY-MM-DD)}
        {--to= : Hanya transaksi sampai tanggal ini (YYYY-MM-DD)}';

    protected $description = 'Hitung ulang profit transaksi dengan rumus akurasi keuangan (dry-run kecuali --fix)';

    public function handle(FinancialFlowService $flow, ProfitCalculator $calculator): int
    {
        $fix = (bool) $this->option('fix');

        $query = Transaction::query()
            ->with(['details.modifiers', 'details.product', 'adjustments', 'profits'])
            ->when($this->option('from'), fn ($q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($this->option('to'), fn ($q, $to) => $q->whereDate('created_at', '<=', $to))
            ->orderBy('id');

        $checked = 0;
        $changed = 0;
        $totalOld = 0;
        $totalNew = 0;

        $query->chunkById(200, function ($transactions) use ($flow, $calculator, $fix, &$checked, &$changed, &$totalOld, &$totalNew) {
            foreach ($transactions as $transaction) {
                if ($transaction->details->isEmpty()) {
                    continue;
                }

                $checked++;
                $rows = $this->expectedProfitRows($transaction, $flow, $calculator);
                $newTotal = array_sum(array_column($rows, 'total'));
                $oldTotal = (int) $transaction->profits->sum('total');
                $totalOld += $oldTotal;
                $totalNew += $newTotal;

                if ($newTotal === $oldTotal && $this->rowsMatch($transaction, $rows)) {
                    continue;
                }

                $changed++;
                $this->line(sprintf(
                    '%s %s: profit lama %s -> baru %s (selisih %s)',
                    $transaction->invoice,
                    $transaction->created_at?->format('Y-m-d'),
                    number_format($oldTotal, 0, ',', '.'),
                    number_format($newTotal, 0, ',', '.'),
                    number_format($newTotal - $oldTotal, 0, ',', '.')
                ));

                if ($fix) {
                    DB::transaction(function () use ($transaction, $rows) {
                        $transaction->profits()->delete();
                        foreach ($rows as $row) {
                            $profit = new Profit([
                                'transaction_id' => $transaction->id,
                                'transaction_detail_id' => $row['transaction_detail_id'],
                                'kind' => $row['kind'],
                                'total' => $row['total'],
                            ]);
                            // Pertahankan tanggal transaksi agar
                            // profit harian tidak berpindah hari.
                            $profit->forceFill([
                                'created_at' => $transaction->created_at,
                                'updated_at' => $transaction->created_at,
                            ])->save();
                        }
                    });
                }
            }
        });

        $this->info(sprintf(
            '%s: %d transaksi diperiksa, %d berubah, total profit %s -> %s (selisih %s).',
            $fix ? 'Selesai ditulis' : 'Dry-run (tidak ada yang ditulis; jalankan dengan --fix untuk menulis)',
            $checked,
            $changed,
            number_format($totalOld, 0, ',', '.'),
            number_format($totalNew, 0, ',', '.'),
            number_format($totalNew - $totalOld, 0, ',', '.')
        ));

        return self::SUCCESS;
    }

    /**
     * Baris profits yang seharusnya ada untuk transaksi ini.
     *
     * @return array<int, array{transaction_detail_id:?int, kind:string, total:int}>
     */
    private function expectedProfitRows(Transaction $transaction, FinancialFlowService $flow, ProfitCalculator $calculator): array
    {
        $rows = [];
        $lineProfits = $calculator->transactionLineProfits($transaction, $flow);

        foreach ($transaction->details as $detail) {
            $rows[] = [
                'transaction_detail_id' => $detail->id,
                'kind' => 'line',
                'total' => $lineProfits[$detail->id] ?? 0,
            ];
        }

        $additive = $flow->additiveProfitTotal($transaction);
        if ($additive !== 0) {
            $rows[] = [
                'transaction_detail_id' => null,
                'kind' => 'adjustment',
                'total' => $additive,
            ];
        }

        // Pembalikan retur selesai, kumulatif per detail.
        $returnedByDetail = DB::table('sales_returns')
            ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sales_returns.id')
            ->where('sales_returns.transaction_id', $transaction->id)
            ->where('sales_returns.status', SalesReturnStatus::Completed->value)
            ->groupBy('sri.transaction_detail_id')
            ->selectRaw('sri.transaction_detail_id, SUM(sri.qty_return) as qty_returned')
            ->pluck('qty_returned', 'transaction_detail_id');

        foreach ($transaction->details as $detail) {
            $qtyReturned = (int) ($returnedByDetail[$detail->id] ?? 0);
            if ($qtyReturned < 1) {
                continue;
            }

            $rows[] = [
                'transaction_detail_id' => $detail->id,
                'kind' => 'return',
                'total' => -$calculator->returnReversal(
                    $lineProfits[$detail->id] ?? 0,
                    (int) $detail->qty,
                    0,
                    $qtyReturned
                ),
            ];
        }

        return $rows;
    }

    private function rowsMatch(Transaction $transaction, array $rows): bool
    {
        $existing = $transaction->profits
            ->map(fn ($profit) => [
                'transaction_detail_id' => $profit->transaction_detail_id,
                'kind' => $profit->kind ?? 'line',
                'total' => (int) $profit->total,
            ])
            ->sortBy(fn ($row) => [$row['kind'], $row['transaction_detail_id'] ?? 0, $row['total']])
            ->values()
            ->all();

        $expected = collect($rows)
            ->sortBy(fn ($row) => [$row['kind'], $row['transaction_detail_id'] ?? 0, $row['total']])
            ->values()
            ->all();

        return $existing === $expected;
    }
}
