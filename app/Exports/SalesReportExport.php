<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Export Laporan Penjualan (.xlsx, tiga sheet).
 *
 * Sheet "Ringkasan" memuat angka yang sama dengan kartu ringkasan di
 * halaman (pendapatan sudah neto dari retur penjualan yang selesai).
 * Sheet "Detail" memuat baris transaksi yang sama dengan tabel halaman,
 * ditambah kolom Retur dan Total Bersih supaya jumlah kolom Total Bersih
 * cocok dengan Pendapatan Bersih di ringkasan.
 * Sheet "Produk" memuat satu baris per produk terjual (detail
 * transaksi) dengan kolom Retur, Total Bersih, dan Profit per baris;
 * jumlah Profit per transaksi sama dengan kolom Profit di Detail.
 */
class SalesReportExport implements WithMultipleSheets
{
    /**
     * @param  array{rows: Collection, summary: array}  $exportData
     */
    public function __construct(
        protected array $exportData,
        protected string $periodLabel,
    ) {}

    public function sheets(): array
    {
        $exportData = $this->exportData;
        $periodLabel = $this->periodLabel;

        // WithStrictNullComparison: nilai 0 (mis. diskon 0, retur 0) harus
        // tertulis sebagai angka 0, bukan sel kosong.
        $summarySheet = new class($exportData['summary'], $periodLabel) implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithTitle
        {
            public function __construct(
                protected array $summary,
                protected string $periodLabel,
            ) {}

            public function array(): array
            {
                return [
                    ['Laporan Penjualan'],
                    ['Periode', $this->periodLabel],
                    ['Jumlah Transaksi', (int) ($this->summary['orders_count'] ?? 0)],
                    ['Pendapatan Bersih', (int) ($this->summary['revenue_total'] ?? 0)],
                    ['Total Profit', (int) ($this->summary['profit_total'] ?? 0)],
                    ['Item Terjual', (int) ($this->summary['items_sold'] ?? 0)],
                    ['Diskon Diberikan', (int) ($this->summary['discount_total'] ?? 0)],
                    ['Rata-rata Order', (int) ($this->summary['average_order'] ?? 0)],
                ];
            }

            public function title(): string
            {
                return 'Ringkasan';
            }
        };

        $detailSheet = new class($exportData['rows']) implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
        {
            protected int $rowNumber = 0;

            public function __construct(
                protected Collection $rows,
            ) {}

            public function collection(): Collection
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return ['No', 'Invoice', 'Tanggal', 'Pelanggan', 'Kasir', 'Item', 'Total', 'Retur', 'Total Bersih', 'Profit'];
            }

            public function map($transaction): array
            {
                $this->rowNumber++;
                $returned = (int) ($transaction->returned_total ?? 0);

                return [
                    $this->rowNumber,
                    $transaction->invoice,
                    $transaction->created_at->format('Y-m-d H:i:s'),
                    $transaction->customer?->name ?? 'Umum',
                    $transaction->cashier?->name ?? '',
                    (int) ($transaction->total_items ?? 0),
                    (int) $transaction->grand_total,
                    $returned,
                    (int) round($transaction->revenue_total ?? $transaction->grand_total) - $returned,
                    (int) ($transaction->total_profit ?? 0),
                ];
            }

            public function title(): string
            {
                return 'Detail';
            }
        };

        $productSheet = new class($exportData['productRows'] ?? collect()) implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
        {
            protected int $rowNumber = 0;

            public function __construct(
                protected Collection $rows,
            ) {}

            public function collection(): Collection
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return ['No', 'Invoice', 'Tanggal', 'Pelanggan', 'Kasir', 'Nama Produk', 'Item / Qty', 'Total', 'Retur', 'Total Bersih', 'Profit'];
            }

            public function map($row): array
            {
                $this->rowNumber++;
                $total = (int) round($row->total ?? 0);
                $returned = (int) round($row->returned_total ?? 0);

                return [
                    $this->rowNumber,
                    $row->invoice,
                    Carbon::parse($row->created_at)->format('Y-m-d H:i:s'),
                    $row->customer_name ?? 'Umum',
                    $row->cashier_name ?? '',
                    $row->product_title,
                    (int) ($row->qty ?? 0),
                    $total,
                    $returned,
                    $total - $returned,
                    (int) round($row->profit ?? 0),
                ];
            }

            public function title(): string
            {
                return 'Produk';
            }
        };

        return [$summarySheet, $detailSheet, $productSheet];
    }
}
