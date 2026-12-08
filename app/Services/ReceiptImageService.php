<?php

namespace App\Services;

use App\Models\Transaction;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Picqer\Barcode\BarcodeGeneratorPNG;

/**
 * Render struk 58mm menjadi gambar PNG (lebar 384px, setara kertas
 * thermal 58mm) untuk dikirim lewat WhatsApp.
 *
 * Isi baris teks sama persis dengan struk thermal 58mm
 * (ThermalPrintService::generateReceiptText), ditambah:
 * - logo toko di atas bila toggle receipt_show_logo aktif dan file
 *   logo bisa dibaca GD,
 * - QR QRIS asli (bukan teks) bila pembayaran memakai QRIS,
 * - barcode CODE128 asli di paling bawah bila toggle
 *   receipt_show_barcode aktif.
 *
 * Hanya memakai GD (tersedia di Laragon/Windows) — Imagick tidak ada
 * di mesin Reza dan tidak boleh jadi ketergantungan. Matriks QR dari
 * bacon-qr-code (sudah ada lewat simple-qrcode) digambar manual ke
 * PNG, barcode dari picqer yang sudah dipakai PDF.
 */
class ReceiptImageService
{
    public const WIDTH = 384;

    private const PADDING = 12;

    private const CHARS = 32;

    private const LINE_HEIGHT = 19;

    public function __construct(
        private readonly ThermalPrintService $thermalPrintService,
        private readonly ReceiptDisplayService $display,
    ) {}

    /**
     * PNG biner struk 58mm transaksi.
     *
     * @throws \RuntimeException bila GD tidak tersedia / render gagal,
     *                           dengan pesan yang bisa dicatat di log.
     */
    public function renderPng(Transaction $transaction): string
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatetruecolor')) {
            throw new \RuntimeException(
                'Ekstensi GD PHP tidak aktif, gambar struk tidak bisa dibuat. Aktifkan extension=gd di php.ini lalu restart server.'
            );
        }

        $transaction->loadMissing(['details.product', 'details.modifiers', 'cashier', 'customer', 'warehouse.outlet', 'adjustments']);
        $outlet = $transaction->warehouse?->outlet;
        $toggles = $this->display->togglesForOutlet($outlet);
        $header = $this->display->storeHeaderForOutlet($outlet);

        $qrString = $transaction->qr_string
            ?: $transaction->tenders()->where('method', 'qris')->value('qr_string');
        $showBarcode = (bool) ($toggles['receipt_show_barcode'] ?? true);
        $logo = ($toggles['receipt_show_logo'] ?? true)
            ? $this->loadLogo($header['logo'] ?? null)
            : null;

        $segments = $this->segments($transaction, (bool) $qrString);

        $logoHeight = $logo ? $this->scaledLogoSize($logo)[1] + 8 : 0;
        $height = self::PADDING * 2 + $logoHeight;
        foreach ($segments as $segment) {
            $height += match ($segment['type']) {
                'qris' => $this->qrSize($qrString) + 3 * self::LINE_HEIGHT + 8,
                'barcode' => 58,
                default => self::LINE_HEIGHT,
            };
        }
        if ($showBarcode) {
            $height += 58;
        }

        $image = imagecreatetruecolor(self::WIDTH, max(1, $height));
        if ($image === false) {
            throw new \RuntimeException('Gagal membuat gambar struk (GD).');
        }
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        imagefill($image, 0, 0, $white);

        $y = self::PADDING;
        if ($logo) {
            [$logoWidth, $logoDrawHeight] = $this->scaledLogoSize($logo);
            $x = (int) ((self::WIDTH - $logoWidth) / 2);
            imagealphablending($image, true);
            imagecopyresampled(
                $image, $logo, $x, $y, 0, 0,
                $logoWidth, $logoDrawHeight, imagesx($logo), imagesy($logo)
            );
            imagedestroy($logo);
            $y += $logoDrawHeight + 8;
        }

        foreach ($segments as $segment) {
            if ($segment['type'] === 'qris') {
                $y = $this->drawQris($image, $black, $y, $transaction, (string) $qrString);

                continue;
            }
            $this->drawLine($image, $black, $segment['text'], $y, $segment['bold'] ?? false);
            $y += self::LINE_HEIGHT;
        }

        if ($showBarcode) {
            $this->drawBarcode($image, $y, (string) $transaction->invoice);
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        if ($png === '' || ! str_starts_with($png, "\x89PNG")) {
            throw new \RuntimeException('Gagal membuat gambar struk (PNG kosong).');
        }

        return $png;
    }

    /**
     * Baris struk 58mm sebagai segmen gambar. Baris barcode teks palsu
     * (blok █) dibuang karena barcode asli digambar terpisah; blok teks
     * QRIS diganti segmen QR asli di posisi yang sama (urutan footer:
     * QRIS -> teks footer -> barcode).
     *
     * @return array<int, array{type: string, text?: string, bold?: bool}>
     */
    private function segments(Transaction $transaction, bool $hasQris): array
    {
        $lines = explode("\n", trim($this->thermalPrintService->generateReceiptText($transaction, '58mm')));
        $segments = [];
        $firstText = true;

        for ($i = 0; $i < count($lines); $i++) {
            $line = rtrim($lines[$i]);
            if (str_contains($line, '█')) {
                continue;
            }
            if ($hasQris && trim($line) === 'Scan QRIS !') {
                $segments[] = ['type' => 'qris'];
                $i += 2; // lewati baris nominal + "Pembayaran Non Tunai"

                continue;
            }
            $segments[] = [
                'type' => 'text',
                'text' => $line,
                'bold' => $firstText || str_starts_with(trim($line), 'TOTAL'),
            ];
            if (trim($line) !== '') {
                $firstText = false;
            }
        }

        return $segments;
    }

    private function drawLine($image, int $color, string $text, int $y, bool $bold): void
    {
        if (trim($text) === '') {
            return;
        }

        $font = $this->fontPath($bold);
        if ($font === null) {
            // Fallback font bawaan GD (9px/karakter, 32 karakter muat).
            imagestring($image, 5, self::PADDING, $y, $text, $color);

            return;
        }

        $size = $this->fontSize($font);
        imagettftext($image, $size, 0, self::PADDING, $y + $size + 2, $color, $font, $text);
    }

    private function fontPath(bool $bold): ?string
    {
        $candidates = $bold
            ? [
                base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono-Bold.ttf'),
                public_path('inter/Inter_24pt-Bold.ttf'),
            ]
            : [
                base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf'),
                public_path('inter/Inter_24pt-Regular.ttf'),
            ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Ukuran font agar 32 karakter monospace pas selebar area cetak.
     */
    private function fontSize(string $font): float
    {
        static $cache = [];
        if (isset($cache[$font])) {
            return $cache[$font];
        }

        $available = self::WIDTH - self::PADDING * 2;
        $size = 14.0;
        while ($size > 8) {
            $box = imagettfbbox($size, 0, $font, str_repeat('M', self::CHARS));
            if ($box !== false && ($box[2] - $box[0]) <= $available) {
                break;
            }
            $size -= 0.5;
        }

        return $cache[$font] = $size;
    }

    private function loadLogo(?string $logo)
    {
        if (! $logo) {
            return null;
        }

        $path = null;
        if (str_contains($logo, '/storage/')) {
            $relative = ltrim(substr($logo, strpos($logo, '/storage/') + strlen('/storage/')), '/');
            foreach ([public_path('storage/'.$relative), storage_path('app/public/'.$relative)] as $candidate) {
                if (is_file($candidate)) {
                    $path = $candidate;
                    break;
                }
            }
        } elseif (! str_starts_with($logo, 'http')) {
            $path = storage_path('app/public/'.ltrim($logo, '/'));
        }

        if (! $path || ! is_file($path)) {
            return null;
        }

        // SVG tidak bisa dibaca GD; logo raster (png/jpg/gif/webp) saja.
        if (str_ends_with(strtolower($path), '.svg')) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false || $contents === '') {
            return null;
        }

        $image = @imagecreatefromstring($contents);

        return $image === false ? null : $image;
    }

    /** @return array{0: int, 1: int} */
    private function scaledLogoSize($logo): array
    {
        $maxWidth = 170;
        $maxHeight = 90;
        $width = imagesx($logo);
        $height = imagesy($logo);
        $scale = min($maxWidth / max(1, $width), $maxHeight / max(1, $height), 1.0);

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    private function qrMatrix(string $qrString): array
    {
        $qrCode = Encoder::encode($qrString, ErrorCorrectionLevel::M());
        $matrix = $qrCode->getMatrix();
        $size = $matrix->getWidth();
        $rows = [];
        for ($y = 0; $y < $size; $y++) {
            $row = [];
            for ($x = 0; $x < $size; $x++) {
                $row[] = $matrix->get($x, $y) === 1;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function qrSize(?string $qrString): int
    {
        if (! $qrString) {
            return 0;
        }
        $modules = count($this->qrMatrix($qrString));
        $module = max(3, (int) floor(250 / max(1, $modules)));

        return $module * $modules;
    }

    private function drawQris($image, int $black, int $y, Transaction $transaction, string $qrString): int
    {
        $rows = $this->qrMatrix($qrString);
        $modules = count($rows);
        $module = max(3, (int) floor(250 / max(1, $modules)));
        $qrPixels = $module * $modules;
        $x0 = (int) ((self::WIDTH - $qrPixels) / 2);

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $colIndex => $filled) {
                if (! $filled) {
                    continue;
                }
                imagefilledrectangle(
                    $image,
                    $x0 + $colIndex * $module,
                    $y + $rowIndex * $module,
                    $x0 + ($colIndex + 1) * $module - 1,
                    $y + ($rowIndex + 1) * $module - 1,
                    $black
                );
            }
        }
        $y += $qrPixels + 4;

        foreach ([
            'Scan QRIS !',
            number_format((int) $transaction->grand_total, 0, ',', '.'),
            'Pembayaran Non Tunai',
        ] as $label) {
            $this->drawLine($image, $black, $this->center($label), $y, false);
            $y += self::LINE_HEIGHT;
        }

        return $y + 4;
    }

    private function drawBarcode($image, int $y, string $invoice): void
    {
        $generator = new BarcodeGeneratorPNG;
        $png = $generator->getBarcode($invoice, $generator::TYPE_CODE_128, 2, 50);
        $barcode = @imagecreatefromstring($png);
        if ($barcode === false) {
            return;
        }

        $maxWidth = self::WIDTH - self::PADDING * 2;
        $width = min(imagesx($barcode), $maxWidth);
        $x = (int) ((self::WIDTH - $width) / 2);
        imagecopyresampled(
            $image, $barcode, $x, $y + 4, 0, 0,
            $width, 50, imagesx($barcode), imagesy($barcode)
        );
        imagedestroy($barcode);
    }

    private function center(string $text): string
    {
        $pad = (int) max(0, (self::CHARS - mb_strlen($text)) / 2);

        return str_repeat(' ', $pad).$text;
    }
}
