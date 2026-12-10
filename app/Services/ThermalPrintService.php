<?php

namespace App\Services;

use App\Enums\OrderType;
use App\Models\CashierShift;
use App\Models\ShiftCashMovement;
use App\Models\Transaction;
use App\Support\AppIdentity;

class ThermalPrintService
{
    public function generateReceiptText(Transaction $transaction, string $paperSize = '80mm'): string
    {
        $outlet = $transaction->warehouse?->outlet;
        // Header dari Profil Toko per outlet (telepon satu, nomor toko); logo tidak dicetak di teks thermal.
        $display = app(ReceiptDisplayService::class);
        $header = $display->storeHeaderForOutlet($outlet);
        $timezone = ReceiptDisplayService::timezone();
        $toggles = $display->togglesForOutlet($outlet);
        $maxWidth = $paperSize === '58mm' ? 32 : 48;

        $lines = [];
        $lines[] = '';
        if ($toggles['receipt_show_store_name']) {
            $lines[] = $this->center(strtoupper($header['name']), $maxWidth);
        }
        if ($toggles['receipt_show_store_address'] && $header['address']) {
            foreach (explode("\n", wordwrap($header['address'], $maxWidth, "\n", true)) as $addressLine) {
                $lines[] = $this->center($addressLine, $maxWidth);
            }
        }
        if ($toggles['receipt_show_store_phone'] && $header['phone']) {
            $lines[] = $this->center('Telp: '.$header['phone'], $maxWidth);
        }
        if ($toggles['receipt_show_store_email'] && $header['email']) {
            $lines[] = $this->center('Email: '.$header['email'], $maxWidth);
        }
        if ($toggles['receipt_show_store_website'] && $header['website']) {
            $lines[] = $this->center($header['website'], $maxWidth);
        }
        $lines[] = $this->mainLine($maxWidth, $paperSize);
        $lines[] = $this->left('No: '.($transaction->invoice ?? ''), $maxWidth);
        $lines[] = $this->left('Tgl: '.($transaction->created_at?->copy()->setTimezone($timezone)->format('d/m/Y H:i') ?? ''), $maxWidth);
        $lines[] = $this->left('Kasir: '.($transaction->cashier?->name ?? '-'), $maxWidth);
        $lines[] = $this->left('Pelanggan: '.($transaction->customer?->name ?? 'Umum'), $maxWidth);
        if ($transaction->order_type instanceof OrderType) {
            $lines[] = $this->left('Tipe: '.$transaction->order_type->label(), $maxWidth);
        }
        $lines[] = $this->mainLine($maxWidth, $paperSize);

        $transaction->loadMissing(['details.product', 'details.modifiers']);

        foreach ($transaction->details as $detail) {
            $title = mb_substr($detail->product?->title ?? 'Produk', 0, $maxWidth - 10);
            $linePrice = number_format((int) $detail->price, 0, ',', '.');
            $lineTotal = "{$detail->qty}x @ ".number_format((int) ($detail->unit_price ?: $detail->price / max(1, $detail->qty)), 0, ',', '.');
            $lines[] = $this->left($title, $maxWidth);

            foreach ($detail->modifiers as $modifier) {
                $modifierQty = max(1, (int) ($modifier->qty ?? 1));
                $delta = (int) $modifier->price_delta * $modifierQty;
                $suffix = $delta === 0
                    ? ''
                    : ' ('.($delta > 0 ? '+' : '-').number_format(abs($delta), 0, ',', '.').')';
                $qtyLabel = $modifierQty > 1 ? ' x'.$modifierQty : '';

                $lines[] = $this->left('  + '.mb_substr($modifier->name, 0, $maxWidth - 6).$qtyLabel.$suffix, $maxWidth);
            }

            if ($detail->pricing_rule_kind === 'buy_x_get_y' && (int) $detail->discount_total > 0) {
                // Item get tidak tersimpan sebagai detail terpisah: qty
                // gratis diturunkan dari discount_total / harga dasar.
                $freeQty = min(
                    max(1, (int) $detail->qty),
                    max(1, (int) $detail->base_unit_price > 0
                        ? (int) round($detail->discount_total / $detail->base_unit_price)
                        : (int) $detail->qty)
                );
                $lines[] = $this->left("  + Hadiah promo: {$freeQty}x GRATIS", $maxWidth);
            }

            if ($detail->note) {
                $lines[] = $this->left('  Catatan: '.mb_substr($detail->note, 0, $maxWidth - 12), $maxWidth);
            }

            if ((int) $detail->discount_total > 0 && ($detail->pricing_group_label || $detail->pricing_rule_name)) {
                $lines[] = $this->leftRight(
                    'Promo: '.($detail->pricing_group_label ?: $detail->pricing_rule_name),
                    number_format((int) $detail->base_unit_price, 0, ',', '.'),
                    $maxWidth
                );
            }

            $lines[] = $this->leftRight($lineTotal, $linePrice, $maxWidth);
        }

        $lines[] = $this->line($maxWidth);
        $promoDiscount = (int) $transaction->details->sum('discount_total');
        $voucherDiscount = (int) ($transaction->customer_voucher_discount ?? 0);
        $loyaltyDiscount = (int) ($transaction->loyalty_discount_total ?? 0);
        $taxExclusive = (int) ($transaction->tax_exclusive_total ?? $transaction->tax_total ?? 0);
        $taxInclusive = (int) ($transaction->tax_inclusive_total ?? 0);
        $subtotal = ($transaction->grand_total ?? 0) + ($transaction->discount ?? 0) - ($transaction->shipping_cost ?? 0) - $taxExclusive
            + (int) ($transaction->custom_reducing_total ?? 0) - (int) ($transaction->custom_additive_total ?? 0)
            + $promoDiscount + $voucherDiscount + $loyaltyDiscount;
        $lines[] = $this->leftRight('Subtotal', number_format($subtotal, 0, ',', '.'), $maxWidth);
        if ($promoDiscount > 0) {
            $lines[] = $this->leftRight('Promo', '-'.number_format($promoDiscount, 0, ',', '.'), $maxWidth);
        }
        if (($transaction->discount ?? 0) > 0) {
            $lines[] = $this->leftRight('Diskon', '-'.number_format((int) $transaction->discount, 0, ',', '.'), $maxWidth);
        }
        if ($voucherDiscount > 0) {
            $lines[] = $this->leftRight('Voucher', '-'.number_format($voucherDiscount, 0, ',', '.'), $maxWidth);
        }
        if ($loyaltyDiscount > 0) {
            $lines[] = $this->leftRight('Redeem Poin', '-'.number_format($loyaltyDiscount, 0, ',', '.'), $maxWidth);
        }
        $transaction->loadMissing('adjustments');
        foreach ($transaction->adjustments as $adjustment) {
            $sign = $adjustment->field_type === 'subtract' ? '-' : '+';
            $lines[] = $this->leftRight(
                $adjustment->field_name,
                $sign.number_format((int) $adjustment->amount, 0, ',', '.'),
                $maxWidth
            );
        }
        if ($taxExclusive > 0) {
            $lines[] = $this->leftRight('PPN', '+'.number_format($taxExclusive, 0, ',', '.'), $maxWidth);
        }
        if ($taxInclusive > 0) {
            $lines[] = $this->leftRight('Termasuk PPN', number_format($taxInclusive, 0, ',', '.'), $maxWidth);
        }
        if (($transaction->shipping_cost ?? 0) > 0) {
            $lines[] = $this->leftRight('Ongkir', number_format((int) $transaction->shipping_cost, 0, ',', '.'), $maxWidth);
        }
        $lines[] = $this->leftRight('TOTAL', number_format((int) $transaction->grand_total, 0, ',', '.'), $maxWidth);

        $tenders = $transaction->relationLoaded('tenders')
            ? $transaction->tenders
            : $transaction->tenders()->get();

        if ($tenders->isNotEmpty()) {
            foreach ($tenders as $tender) {
                $label = match ($tender->method) {
                    'cash' => 'Tunai',
                    'bank_transfer' => 'Transfer Bank',
                    'midtrans' => 'Midtrans',
                    'xendit' => 'Xendit',
                    'qris' => 'QRIS',
                    default => ucfirst(str_replace('_', ' ', $tender->method)),
                };
                $lines[] = $this->leftRight($label, number_format((int) $tender->amount, 0, ',', '.'), $maxWidth);
                if ($tender->method === 'cash' && $tender->change > 0) {
                    $lines[] = $this->leftRight('Kembali', number_format((int) $tender->change, 0, ',', '.'), $maxWidth);
                }
            }
        } else {
            $methodLabel = match (strtolower((string) $transaction->payment_method)) {
                'qris' => 'QRIS',
                'midtrans' => 'MIDTRANS',
                'xendit' => 'XENDIT',
                'bank_transfer' => 'TRANSFER BANK',
                default => 'TUNAI',
            };
            $paidAmount = $methodLabel === 'TUNAI' && ($transaction->cash ?? 0) > 0
                ? (int) $transaction->cash
                : (int) $transaction->grand_total;
            $lines[] = $this->leftRight("Bayar ({$methodLabel})", number_format($paidAmount, 0, ',', '.'), $maxWidth);
            if (($transaction->change ?? 0) > 0) {
                $lines[] = $this->leftRight('Kembali', number_format((int) $transaction->change, 0, ',', '.'), $maxWidth);
            }
        }

        $lines[] = $this->mainLine($maxWidth, $paperSize);
        if ($transaction->note) {
            foreach (explode("\n", wordwrap($transaction->note, $maxWidth, "\n", true)) as $noteLine) {
                $lines[] = $this->left('Cat: '.$noteLine, $maxWidth);
            }
        }
        // Urutan footer: QRIS -> teks footer -> barcode paling bawah,
        // tanpa teks TRX/invoice di dekat barcode.
        $qrString = $transaction->qr_string
            ?: $tenders->firstWhere('method', 'qris')?->qr_string;
        if ($qrString) {
            $lines[] = $this->center('Scan QRIS !', $maxWidth);
            $lines[] = $this->center(number_format((int) $transaction->grand_total, 0, ',', '.'), $maxWidth);
            $lines[] = $this->center('Pembayaran Non Tunai', $maxWidth);
        }
        $footerText = $display->footerTextForOutlet($outlet);
        if ($footerText !== '') {
            foreach (explode("\n", $footerText) as $footerLine) {
                $lines[] = $this->center($footerLine, $maxWidth);
            }
        } else {
            $lines[] = $this->center('Terima kasih', $maxWidth);
            $lines[] = $this->center('Barang yang sudah dibeli', $maxWidth);
            $lines[] = $this->center('tidak dapat ditukar/dikembalikan', $maxWidth);
        }
        if ($toggles['receipt_show_barcode']) {
            $lines[] = $this->center($this->barcodeBars((string) $transaction->invoice, $maxWidth), $maxWidth);
        }
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateReceiptHtml(Transaction $transaction): string
    {
        $text = $this->generateReceiptText($transaction, '80mm');

        return $this->wrapHtml('Struk '.$transaction->invoice, $text);
    }

    /**
     * Dokumen HTML lengkap untuk halaman print thermal: tanpa <head>
     * browser memakai favicon bawaan, jadi title + favicon/manifest
     * Pengaturan Umum (AppIdentity) selalu disertakan. Isi <pre>
     * tidak berubah dari format thermal semula.
     */
    private function wrapHtml(string $title, string $text): string
    {
        $identity = app(AppIdentity::class);

        return '<!DOCTYPE html>'."\n"
            .'<html lang="id">'."\n"
            .'<head>'."\n"
            .'    <meta charset="utf-8">'."\n"
            .'    <meta name="viewport" content="width=device-width, initial-scale=1">'."\n"
            .'    '.$identity->iconLinksHtml()."\n"
            .'    <title>'.e($title.' - '.$identity->title()).'</title>'."\n"
            .'</head>'."\n"
            .'<body style="margin:0;">'
            .'<pre style="font-family:monospace;font-size:12px;line-height:1.4;width:80mm;margin:0;padding:4mm;">'.e($text).'</pre>'
            .'</body>'."\n"
            .'</html>';
    }

    public function generateShiftReportText(CashierShift $shift, string $paperSize = '80mm', string $reportType = 'X'): string
    {
        $outlet = $shift->warehouse?->outlet;
        $header = app(ReceiptDisplayService::class)->storeHeaderForOutlet($outlet);
        $storeName = $header['name'];
        $storeAddress = $header['address'];
        $timezone = ReceiptDisplayService::timezone();
        $maxWidth = $paperSize === '58mm' ? 32 : 48;
        $isX = $reportType === 'X';

        $lines = [];
        $lines[] = '';
        $lines[] = $this->center(strtoupper($storeName ?? 'TOKO ANDA'), $maxWidth);
        if ($storeAddress) {
            $lines[] = $this->center($storeAddress, $maxWidth);
        }
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->center("LAPORAN {$reportType} — SHIFT #{$shift->id}", $maxWidth);
        $lines[] = $this->line($maxWidth);
        // Label mentok kiri, isi mentok kanan (seperti baris angka di bawah).
        // Batas kanan dilonggarkan dari default 14 agar nama dan tanggal
        // (16 karakter) tidak terpotong.
        $lines[] = $this->leftRight('Kasir:', $shift->user?->name ?? '-', $maxWidth, $maxWidth - 8);
        $lines[] = $this->leftRight('Gudang:', $shift->warehouse?->name ?? '-', $maxWidth, $maxWidth - 8);
        $lines[] = $this->leftRight('Buka:', $shift->opened_at?->copy()->setTimezone($timezone)->format('d/m/Y H:i') ?? '-', $maxWidth, $maxWidth - 8);

        if ($shift->closed_at) {
            $lines[] = $this->leftRight('Tutup:', $shift->closed_at->copy()->setTimezone($timezone)->format('d/m/Y H:i'), $maxWidth, $maxWidth - 8);
        }

        // Kolom ringkasan di cashier_shifts baru terisi saat shift ditutup.
        // Untuk shift yang masih berjalan (Laporan X) angka harus dihitung
        // langsung dari transaksi shift ini, kalau tidak semuanya nol.
        // Shift yang sudah ditutup memakai snapshot final saat penutupan
        // (Laporan Z).
        $summary = $shift->isOpen()
            ? app(CashierShiftService::class)->calculateSummary($shift)
            : [
                'cash_sales_total' => (int) $shift->cash_sales_total,
                'non_cash_sales_total' => (int) $shift->non_cash_sales_total,
                'cash_refund_total' => (int) $shift->cash_refund_total,
                'non_cash_refund_total' => (int) $shift->non_cash_refund_total,
                'transactions_count' => (int) $shift->transactions_count,
                'sales_returns_count' => (int) $shift->sales_returns_count,
                'expected_cash' => (int) $shift->expected_cash,
            ];

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Penjualan Tunai', number_format((int) $summary['cash_sales_total'], 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Penjualan Non Tunai', number_format((int) $summary['non_cash_sales_total'], 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Retur Tunai', '-'.number_format((int) $summary['cash_refund_total'], 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('Retur Non Tunai', '-'.number_format((int) $summary['non_cash_refund_total'], 0, ',', '.'), $maxWidth);

        if ($shift->relationLoaded('cashMovements')) {
            $movements = $shift->cashMovements;
        } else {
            $movements = $shift->cashMovements()->get();
        }

        foreach ($movements as $movement) {
            $label = $movement->type === ShiftCashMovement::TYPE_IN ? 'Kas Masuk' : 'Kas Keluar';
            $lines[] = $this->leftRight($label, number_format((int) $movement->amount, 0, ',', '.'), $maxWidth);
            if ($movement->note) {
                $lines[] = $this->left('  ('.mb_substr($movement->note, 0, $maxWidth - 3).')', $maxWidth);
            }
        }

        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('Total Transaksi', (string) $summary['transactions_count'], $maxWidth);
        $lines[] = $this->leftRight('Total Retur', (string) $summary['sales_returns_count'], $maxWidth);
        $lines[] = $this->line($maxWidth);
        $lines[] = $this->leftRight('MODAL AWAL', number_format((int) $shift->opening_cash, 0, ',', '.'), $maxWidth);
        $lines[] = $this->leftRight('EXPECTED CASH', number_format((int) $summary['expected_cash'], 0, ',', '.'), $maxWidth);

        if ($shift->actual_cash !== null) {
            $lines[] = $this->leftRight('KAS FISIK', number_format((int) $shift->actual_cash, 0, ',', '.'), $maxWidth);
            $diffLabel = ($shift->cash_difference ?? 0) === 0
                ? 'SELISIH (BALANCE)'
                : 'SELISIH';
            $lines[] = $this->leftRight($diffLabel, number_format((int) $shift->cash_difference, 0, ',', '.'), $maxWidth);
        }

        $lines[] = $this->line($maxWidth);

        if ($shift->close_notes) {
            $lines[] = $this->left('Catatan: '.mb_substr($shift->close_notes, 0, $maxWidth - 9), $maxWidth);
        }

        $lines[] = $this->center($isX
            ? 'Laporan sementara — shift masih berjalan'
            : 'Laporan akhir penutupan shift',
            $maxWidth);
        $lines[] = $this->center('Dicetak '.now($timezone)->format('d/m/Y H:i'), $maxWidth);
        $lines[] = '';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function generateShiftReportHtml(CashierShift $shift, string $reportType = 'X'): string
    {
        $text = $this->generateShiftReportText($shift, '80mm', $reportType);

        return $this->wrapHtml("Laporan {$reportType} Shift #{$shift->id}", $text);
    }

    private function barcodeBars(string $value, int $width): string
    {
        $bars = '';
        foreach (str_split($value) as $index => $char) {
            $bars .= str_repeat('█', 1 + ((ord($char) + $index * 17) % 3)).' ';
        }

        return mb_substr(trim($bars), 0, $width);
    }

    private function center(string $text, int $width): string
    {
        $text = trim($text);
        $len = mb_strlen($text);
        if ($len >= $width) {
            return mb_substr($text, 0, $width);
        }
        $pad = (int) (($width - $len) / 2);

        return str_repeat(' ', max(0, $pad)).$text;
    }

    private function left(string $text, int $width): string
    {
        return mb_substr($text, 0, $width);
    }

    private function leftRight(string $left, string $right, int $width, int $rightMax = 14): string
    {
        $right = mb_substr($right, 0, $rightMax);
        // Kiri hanya dipotong sejauh perlu: label promo panjang di 58mm
        // ("Promo: Beli 2 Gratis 1") tidak terpotong bila kanan pendek.
        $left = mb_substr($left, 0, max(1, $width - mb_strlen($right) - 1));
        $dots = $width - mb_strlen($left) - mb_strlen($right);
        if ($dots < 1) {
            return $left.' '.$right;
        }

        return $left.str_repeat(' ', $dots).$right;
    }

    private function line(int $width): string
    {
        return str_repeat('-', $width);
    }

    /** Garis utama gaya POS lama: 80mm '=', 58mm '-'. */
    private function mainLine(int $width, string $paperSize): string
    {
        return str_repeat($paperSize === '58mm' ? '-' : '=', $width);
    }
}
