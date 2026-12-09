<?php

namespace App\Services;

use App\Enums\OrderType;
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
            if ($segment['type'] === 'meta') {
                $this->drawMeta($image, $black, $segment['label'], $segment['value'], $y);
                $y += self::LINE_HEIGHT;

                continue;
            }
            $this->drawLine($image, $black, $segment['text'], $y, $segment['bold'] ?? false, $segment['align'] ?? 'left');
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
     * Perataan ditentukan dari section struk, BUKAN dari spasi awal teks
     * thermal: header (sebelum garis pemisah pertama) dan footer
     * (setelah garis pemisah terakhir) rata tengah, meta dua kolom
     * (label rata kiri, isi rata kanan), item/total rata kiri. Cara
     * lama menggambar spasi centering apa adanya, tetapi trim() pada
     * seluruh teks membuang spasi awal baris pertama sehingga nama
     * toko melenceng ke kiri.
     *
     * @return array<int, array{type: string, text?: string, label?: string, value?: string, bold?: bool, align?: string}>
     */
    private function segments(Transaction $transaction, bool $hasQris): array
    {
        $lines = explode("\n", $this->thermalPrintService->generateReceiptText($transaction, '58mm'));
        // Buang baris kosong di awal/akhir saja; spasi di dalam baris utuh.
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }
        while ($lines !== [] && trim(end($lines)) === '') {
            array_pop($lines);
        }

        $segments = [];
        $firstText = true;
        $metaEmitted = false;
        // Section: 0 header, 1 meta, 2 item, 3 total, 4 footer.
        $section = 0;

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

            $isSeparator = (bool) preg_match('/^-{10,}$/', trim($line));

            // Meta dua kolom: label rata kiri, isi rata kanan di
            // margin yang sama dengan angka total. Nilai diambil
            // utuh dari transaksi (teks thermal memotong 32 karakter)
            // lalu dibungkus, jadi nama panjang tampil penuh.
            if ($section === 1 && preg_match('/^(No|Tgl|Kasir|Pelanggan|Tipe):/', trim($line))) {
                if (! $metaEmitted) {
                    foreach ($this->metaRows($transaction) as [$label, $value]) {
                        foreach ($this->metaSegments($label, $value) as $metaSegment) {
                            $segments[] = $metaSegment;
                        }
                    }
                    $metaEmitted = true;
                    $firstText = false;
                }

                continue;
            }

            $align = match (true) {
                $isSeparator => 'left',
                $section === 0 => 'center',
                // Footer rata tengah, kecuali catatan transaksi.
                $section >= 4 && ! str_starts_with(trim($line), 'Cat:') => 'center',
                default => 'left',
            };

            $segments[] = [
                'type' => 'text',
                'text' => $line,
                'bold' => $firstText || str_starts_with(trim($line), 'TOTAL'),
                'align' => $align,
            ];
            if (trim($line) !== '') {
                $firstText = false;
            }
            if ($isSeparator) {
                $section++;
            }
        }

        return $segments;
    }

    /**
     * Label + nilai meta sama seperti teks thermal, tanpa potongan
     * 32 karakter.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function metaRows(Transaction $transaction): array
    {
        $rows = [
            ['No:', (string) ($transaction->invoice ?? '')],
            ['Tgl:', $transaction->created_at?->copy()->setTimezone(ReceiptDisplayService::timezone())->format('d/m/Y H:i') ?? ''],
            ['Kasir:', $transaction->cashier?->name ?? '-'],
            ['Pelanggan:', $transaction->customer?->name ?? 'Umum'],
        ];
        if ($transaction->order_type instanceof OrderType) {
            $rows[] = ['Tipe:', $transaction->order_type->label()];
        }

        return $rows;
    }

    /**
     * Baris meta dua kolom. Nilai yang tidak muat di samping label
     * dibungkus (kata panjang dipotong paksa) menjadi baris lanjutan
     * rata kanan tanpa label, supaya tidak menimpa label.
     *
     * @return array<int, array{type: string, label: string, value: string}>
     */
    private function metaSegments(string $label, string $value): array
    {
        if ($value === '') {
            return [['type' => 'meta', 'label' => $label, 'value' => '']];
        }

        $available = max(8, self::CHARS - mb_strlen($label) - 1);
        $chunks = explode("\n", wordwrap($value, $available, "\n", true));

        return array_map(
            fn (int $index, string $chunk) => [
                'type' => 'meta',
                'label' => $index === 0 ? $label : '',
                'value' => $chunk,
            ],
            array_keys($chunks),
            $chunks
        );
    }

    private function drawMeta($image, int $color, string $label, string $value, int $y): void
    {
        if ($label !== '') {
            $this->drawTextAt($image, $color, $label, self::PADDING, $y, false);
        }
        if ($value !== '') {
            $x = self::WIDTH - self::PADDING - $this->textWidth($value, false);
            $this->drawTextAt($image, $color, $value, max(self::PADDING, $x), $y, false);
        }
    }

    private function textWidth(string $text, bool $bold): int
    {
        $font = $this->fontPath($bold);
        if ($font === null) {
            return imagefontwidth(5) * mb_strlen($text);
        }
        $box = imagettfbbox($this->fontSize($font), 0, $font, $text);

        return $box === false ? 0 : $box[2] - $box[0];
    }

    private function drawTextAt($image, int $color, string $text, int $x, int $y, bool $bold): void
    {
        $font = $this->fontPath($bold);
        if ($font === null) {
            imagestring($image, 5, $x, $y, $text, $color);

            return;
        }
        $size = $this->fontSize($font);
        $box = imagettfbbox($size, 0, $font, $text);
        $offset = $box === false ? 0 : $box[0];
        imagettftext($image, $size, 0, $x - $offset, $y + $size + 2, $color, $font, $text);
    }

    private function drawLine($image, int $color, string $text, int $y, bool $bold, string $align = 'left'): void
    {
        if (trim($text) === '') {
            return;
        }

        // Rata tengah: spasi centering teks thermal dibuang, posisi
        // dihitung dari lebar piksel teks. Rata kiri: mulai tepat di
        // margin (indent modifier "  + ..." dipertahankan).
        $drawText = $align === 'center' ? trim($text) : $text;

        $font = $this->fontPath($bold);
        if ($font === null) {
            // Fallback font bawaan GD (9px/karakter, 32 karakter muat).
            $textWidth = imagefontwidth(5) * mb_strlen($drawText);
            $x = $align === 'center'
                ? max(0, (int) ((self::WIDTH - $textWidth) / 2))
                : self::PADDING;
            imagestring($image, 5, $x, $y, $drawText, $color);

            return;
        }

        $size = $this->fontSize($font);
        $x = self::PADDING;
        if ($align === 'center') {
            $box = imagettfbbox($size, 0, $font, $drawText);
            if ($box !== false) {
                $textWidth = $box[2] - $box[0];
                $x = max(0, (int) ((self::WIDTH - $textWidth) / 2) - $box[0]);
            }
        }
        imagettftext($image, $size, 0, $x, $y + $size + 2, $color, $font, $drawText);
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
            $this->drawLine($image, $black, $label, $y, false, 'center');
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
}
