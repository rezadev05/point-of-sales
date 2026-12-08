<?php

namespace App\Http\Controllers\Apps\Documents;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\Warehouse;
use App\Services\OutletAccessService;
use App\Services\ReceiptDisplayService;
use App\Services\ThermalPrintService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Picqer\Barcode\BarcodeGeneratorPNG;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class DocumentController extends Controller
{
    public function __construct(
        private readonly OutletAccessService $outletAccessService,
    ) {}

    private function ensureWarehouseAccess(?Warehouse $warehouse): void
    {
        abort_unless($this->outletAccessService->canUseWarehouse(request()->user(), $warehouse), 404);
    }

    private function ensureFontDirectory(): void
    {
        $fontDir = storage_path('fonts');
        if (! is_dir($fontDir)) {
            @mkdir($fontDir, 0755, true);
        }
    }

    /**
     * Header dokumen (invoice/struk/resi): semua konten dari Profil
     * Toko/identitas toko per outlet, termasuk logo dan website/sosmed.
     */
    private function storeHeader(?Outlet $outlet = null): array
    {
        $header = app(ReceiptDisplayService::class)->storeHeaderForOutlet($outlet);
        $header['logo_data'] = $this->logoData($header['logo'] ?? null);

        return $header;
    }

    private function logoData(?string $logo): ?string
    {
        if (! $logo) {
            return null;
        }

        $localPath = null;
        if (str_starts_with($logo, asset('storage'))) {
            $localPath = public_path(str_replace(asset(''), '', $logo));
        } elseif (str_starts_with($logo, '/storage')) {
            $localPath = public_path($logo);
        }

        return $localPath && file_exists($localPath)
            ? 'data:'.$this->imageMime($localPath).';base64,'.base64_encode(file_get_contents($localPath))
            : null;
    }

    private function imageMime(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };
    }

    private function barcode(string $code): string
    {
        $generator = new BarcodeGeneratorPNG;
        $data = $generator->getBarcode($code, $generator::TYPE_CODE_128);

        return 'data:image/png;base64,'.base64_encode($data);
    }

    public function invoice(string $invoice)
    {
        $this->ensureFontDirectory();

        $transaction = Transaction::with(['details.product', 'details.modifiers', 'cashier', 'customer', 'warehouse.outlet', 'adjustments'])
            ->where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureWarehouseAccess($transaction->warehouse);

        $pdf = Pdf::loadView('pdf.invoice', [
            'transaction' => $transaction,
            'store' => $this->storeHeader($transaction->warehouse?->outlet),
            'timezone' => ReceiptDisplayService::timezone(),
            'barcode' => $this->barcode($transaction->invoice),
        ])->setPaper('a4');

        return $pdf->stream("invoice-{$transaction->invoice}.pdf");
    }

    /**
     * Public version of invoice (no auth needed, but requires the transaction access token).
     */
    public function publicInvoice(string $invoice, Request $request)
    {
        $this->ensureFontDirectory();

        // Token wajib ada: tanpa token, where('access_token', null)
        // berubah jadi whereNull dan transaksi lama bertoken kosong
        // bisa dibuka siapa saja. Link share yang benar selalu
        // membawa ?token=... dari riwayat transaksi/CRM.
        $token = trim((string) $request->query('token', ''));
        abort_if($token === '', 404);

        $transaction = Transaction::with(['details.product', 'details.modifiers', 'cashier', 'customer', 'warehouse.outlet', 'adjustments'])
            ->where('invoice', $invoice)
            ->whereNotNull('access_token')
            ->where('access_token', $token)
            ->firstOrFail();

        $pdf = Pdf::loadView('pdf.invoice', [
            'transaction' => $transaction,
            'store' => $this->storeHeader($transaction->warehouse?->outlet),
            'timezone' => ReceiptDisplayService::timezone(),
            'barcode' => $this->barcode($transaction->invoice),
        ])->setPaper('a4');

        return $pdf->stream("invoice-{$transaction->invoice}.pdf", [
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }

    public function receipt(string $invoice, string $size = '80')
    {
        $this->ensureFontDirectory();

        $transaction = Transaction::with(['details.product', 'details.modifiers', 'cashier', 'customer', 'warehouse.outlet', 'adjustments'])
            ->where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureWarehouseAccess($transaction->warehouse);

        $template = $size === '58' ? 'pdf.receipt_58' : 'pdf.receipt_80';
        $width = $size === '58' ? 164.4 : 226.8; // points (mm*2.8346)
        $outlet = $transaction->warehouse?->outlet;
        $display = app(ReceiptDisplayService::class);
        $header = $display->storeHeaderForOutlet($outlet);
        $header['logo_data'] = $this->logoData($header['logo'] ?? null);
        $qrString = $transaction->qr_string
            ?: $transaction->tenders()->where('method', 'qris')->value('qr_string');
        $receiptSettings = [
            'footer_text' => $display->footerTextForOutlet($outlet),
            ...$display->togglesForOutlet($outlet),
        ];
        $pdf = Pdf::loadView($template, [
            'transaction' => $transaction,
            // Header struk dari Profil Toko per outlet (telepon satu, nomor toko).
            'store' => $header,
            'receipt' => $receiptSettings,
            'timezone' => ReceiptDisplayService::timezone(),
            'qris' => $qrString
                ? 'data:image/svg+xml;base64,'.base64_encode(QrCode::format('svg')->size(300)->margin(2)->generate($qrString))
                : null,
            'barcode' => $this->barcode($transaction->invoice),
        ])->setPaper([0, 0, $width, $this->receiptPaperHeight($transaction, $header, $receiptSettings, (bool) $qrString, $size)], 'portrait');

        return $pdf->stream("receipt-{$transaction->invoice}-{$size}.pdf");
    }

    /**
     * Tinggi kertas struk mengikuti isi, meniru @page POS lama
     * "size: 58mm/80mm auto" (sebelumnya tetap 800pt, sisa kosong panjang).
     */
    private function receiptPaperHeight(Transaction $transaction, array $header, array $receipt, bool $hasQris, string $size): float
    {
        $is58 = $size === '58';
        $lineHeight = ($is58 ? 9 : 10) * 1.25;
        $charsPerLine = $is58 ? 28 : 34;
        $wrap = fn (?string $text) => max(1, (int) ceil(mb_strlen(trim((string) $text)) / $charsPerLine));

        $lines = 4; // garis pemisah
        $lines += 4; // No/Tgl/Kasir/Pelanggan
        $lines += $transaction->order_type ? 1 : 0; // Tipe pesanan
        if (($receipt['receipt_show_store_name'] ?? true) && ! empty($header['name'])) {
            $lines += $wrap($header['name']) + 0.5;
        }
        foreach (['address' => 'receipt_show_store_address', 'phone' => 'receipt_show_store_phone', 'email' => 'receipt_show_store_email', 'website' => 'receipt_show_store_website'] as $field => $toggle) {
            if (($receipt[$toggle] ?? true) && ! empty($header[$field])) {
                $lines += $wrap($header[$field]);
            }
        }
        foreach ($transaction->details as $item) {
            $lines += $wrap($item->product->title ?? 'Produk') + 1.4;
            $lines += $item->modifiers->count();
            if ($item->note) {
                $lines += $wrap($item->note);
            }
            if ($item->discount_total > 0 && ($item->pricing_group_label || $item->pricing_rule_name)) {
                $lines += 1;
            }
            if ($item->pricing_rule_kind === 'buy_x_get_y' && $item->discount_total > 0) {
                $lines += 1; // baris "+ Hadiah promo: Nx GRATIS"
            }
        }
        $lines += 2; // Subtotal + TOTAL
        $lines += ($transaction->details->sum('discount_total') > 0 ? 1 : 0)
            + (($transaction->discount ?? 0) > 0 ? 1 : 0)
            + (($transaction->customer_voucher_discount ?? 0) > 0 ? 1 : 0)
            + (($transaction->loyalty_discount_total ?? 0) > 0 ? 1 : 0)
            + $transaction->adjustments->count()
            + (($transaction->shipping_cost ?? 0) > 0 ? 1 : 0)
            + ((($transaction->tax_exclusive_total ?? $transaction->tax_total ?? 0) > 0) ? 1 : 0)
            + ((($transaction->tax_inclusive_total ?? 0) > 0) ? 1 : 0);
        $lines += 1 + (($transaction->change ?? 0) > 0 ? 1 : 0); // Bayar/Kembali
        $footer = trim((string) ($receipt['footer_text'] ?? ''));
        $lines += $footer !== '' ? collect(explode("\n", $footer))->sum(fn ($l) => $wrap($l)) : 1;

        $height = $lines * $lineHeight + 28; // padding atas/bawah + margin blok
        if (($receipt['receipt_show_logo'] ?? true) && ! empty($header['logo_data'])) {
            $height += 64;
        }
        if ($hasQris) {
            $height += ($is58 ? 42 : 48) * 2.8346 + 3 * $lineHeight + 12;
        }
        if ($receipt['receipt_show_barcode'] ?? true) {
            $height += 36;
        }

        return max(320.0, ceil($height));
    }

    public function shipping(string $invoice)
    {
        $this->ensureFontDirectory();

        $transaction = Transaction::with(['details.product', 'details.modifiers', 'customer', 'cashier', 'warehouse.outlet'])
            ->where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureWarehouseAccess($transaction->warehouse);

        $pdf = Pdf::loadView('pdf.shipping_label', [
            'transaction' => $transaction,
            'store' => $this->storeHeader($transaction->warehouse?->outlet),
            'timezone' => ReceiptDisplayService::timezone(),
            'barcode' => $this->barcode($transaction->invoice),
        ]);

        // Set kertas 150mm x 100mm (dalam Points: 1mm = 2.83465pt)
        // 150mm = 425pt, 100mm = 283pt
        $pdf->setPaper([0, 0, 425, 283], 'landscape');

        return $pdf->stream("shipping-{$transaction->invoice}.pdf");
    }

    public function thermalPrint(string $invoice)
    {
        $transaction = Transaction::with(['details.product', 'details.modifiers', 'cashier', 'customer'])
            ->where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureWarehouseAccess($transaction->warehouse);

        $service = app(ThermalPrintService::class);
        $html = $service->generateReceiptHtml($transaction);

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }

    public function receivable(Receivable $receivable)
    {
        $this->ensureFontDirectory();

        $receivable->load(['customer', 'payments.bankAccount', 'payments.user', 'transaction.warehouse.outlet']);
        $this->ensureWarehouseAccess($receivable->transaction?->warehouse);

        $pdf = Pdf::loadView('pdf.receivable', [
            'receivable' => $receivable,
            'store' => $this->storeHeader($receivable->transaction?->warehouse?->outlet),
            'barcode' => $this->barcode($receivable->invoice),
        ])->setPaper('a5', 'portrait');

        return $pdf->stream("piutang-{$receivable->invoice}.pdf");
    }

    public function payable(Payable $payable)
    {
        $this->ensureFontDirectory();

        $payable->load(['supplier', 'payments.bankAccount', 'payments.user', 'purchaseOrder.warehouse.outlet']);
        $this->ensureWarehouseAccess($payable->purchaseOrder?->warehouse);

        $pdf = Pdf::loadView('pdf.payable', [
            'payable' => $payable,
            'store' => $this->storeHeader($payable->purchaseOrder?->warehouse?->outlet),
            'barcode' => $this->barcode($payable->document_number),
        ])->setPaper('a5', 'portrait');

        return $pdf->stream("hutang-{$payable->document_number}.pdf");
    }
}
