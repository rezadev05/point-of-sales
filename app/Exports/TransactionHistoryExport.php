<?php

namespace App\Exports;

use App\Enums\PaymentStatus;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Export Riwayat Transaksi (.xlsx).
 *
 * Kolom mengikuti tabel di halaman riwayat (ditambah Metode Pembayaran),
 * dan barisnya memakai query/filter yang sama dengan halaman, termasuk
 * batasan gudang dan kasir yang boleh dilihat user.
 */
class TransactionHistoryExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithTitle
{
    protected int $rowNumber = 0;

    public function __construct(
        protected Collection $transactions,
    ) {}

    public function collection(): Collection
    {
        return $this->transactions;
    }

    public function headings(): array
    {
        return ['No', 'Invoice', 'Tanggal', 'Kasir', 'Pelanggan', 'Item', 'Metode Pembayaran', 'Total', 'Status'];
    }

    public function map($transaction): array
    {
        $this->rowNumber++;

        return [
            $this->rowNumber,
            $transaction->invoice,
            $transaction->created_at->format('Y-m-d H:i:s'),
            $transaction->cashier?->name ?? '',
            $transaction->customer?->name ?? 'Umum',
            (int) ($transaction->total_items ?? 0),
            $this->paymentMethodLabel($transaction),
            (int) $transaction->grand_total,
            $this->statusLabel($transaction),
        ];
    }

    public function title(): string
    {
        return 'Riwayat Transaksi';
    }

    protected function paymentMethodLabel($transaction): string
    {
        if ($transaction->payment_method === 'split') {
            return 'Split: '.$transaction->tenders->map(fn ($tender) => $tender->method.' '.$tender->amount)->join(', ');
        }

        return (string) ($transaction->payment_method ?? '');
    }

    protected function statusLabel($transaction): string
    {
        $status = $transaction->payment_status instanceof PaymentStatus
            ? $transaction->payment_status->value
            : (string) ($transaction->payment_status ?? '');

        if ($transaction->payment_method === 'pay_later' && $status !== PaymentStatus::Paid->value) {
            return 'Piutang';
        }

        return match ($status) {
            PaymentStatus::Paid->value => 'Lunas',
            PaymentStatus::Pending->value => 'Pending',
            default => $status,
        };
    }
}
