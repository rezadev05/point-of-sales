<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Identitas aplikasi dari Pengaturan Umum admin: judul website,
 * logo web, dan favicon. Dipakai seluruh permukaan yang menampilkan
 * nama/ikon aplikasi (tab browser, favicon, manifest PWA, ikon PWA,
 * apple-touch-icon, meta og/twitter, JSON-LD) agar perubahan di
 * admin langsung tercermin tanpa build ulang. Kosong = bawaan.
 */
class AppIdentity
{
    public const DEFAULT_TITLE = 'Dikasir';

    public const DEFAULT_DESCRIPTION = 'Sistem kasir online untuk UMKM';

    private ?array $settings = null;

    public function title(): string
    {
        return trim((string) ($this->settings()['website_title'] ?? '')) ?: self::DEFAULT_TITLE;
    }

    public function shortName(): string
    {
        $title = $this->title();

        return mb_strlen($title) > 12 ? mb_substr($title, 0, 12) : $title;
    }

    public function description(): string
    {
        return $this->title() === self::DEFAULT_TITLE
            ? 'POS gratis & open source: multi-warehouse, PPN, loyalty & CRM, WhatsApp gateway, offline mode.'
            : self::DEFAULT_DESCRIPTION;
    }

    /** Path setting favicon custom (relatif storage), atau null. */
    public function faviconPath(): ?string
    {
        return $this->settingPath('favicon');
    }

    public function faviconUrl(): ?string
    {
        return $this->assetUrl($this->faviconPath());
    }

    public function faviconType(): ?string
    {
        return match (strtolower(pathinfo((string) $this->faviconPath(), PATHINFO_EXTENSION))) {
            'ico' => 'image/x-icon',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => null,
        };
    }

    /**
     * Logo web dari Pengaturan Umum saja, atau null = logo bawaan.
     * Logo toko (Profil Toko) tidak pernah dipakai metadata web.
     */
    public function logoPath(): ?string
    {
        return $this->settingPath('web_logo');
    }

    public function logoUrl(): ?string
    {
        return $this->assetUrl($this->logoPath());
    }

    /**
     * Sumber ikon aplikasi: favicon custom menang, lalu logo web
     * Pengaturan Umum. Null = ikon bawaan di public/.
     */
    public function iconSourcePath(): ?string
    {
        foreach ([$this->faviconPath(), $this->logoPath()] as $path) {
            if ($path && $this->localFile($path)) {
                return $path;
            }
        }

        return null;
    }

    public function hasCustomIcon(): bool
    {
        return $this->iconSourcePath() !== null;
    }

    /**
     * Versi identitas untuk cache-busting URL manifest/ikon: berubah
     * setiap admin mengganti judul/logo/favicon, jadi browser dan PWA
     * tidak mengunci identitas lama di cache.
     */
    public function version(): string
    {
        $parts = [
            $this->title(),
            $this->faviconPath(),
            $this->logoPath(),
        ];

        foreach ([$this->faviconPath(), $this->logoPath()] as $path) {
            $file = $path ? $this->localFile($path) : null;
            $parts[] = $file ? (string) @filemtime($file) : '';
        }

        return substr(md5(implode('|', array_map(fn ($p) => (string) $p, $parts))), 0, 10);
    }

    public function manifestUrl(): string
    {
        return url('/manifest.webmanifest').'?v='.$this->version();
    }

    /**
     * Link ikon untuk <head> semua halaman HTML (app.blade.php, QR
     * meja, dokumen thermal, laporan shift, docs API): satu sumber
     * dari Pengaturan Umum agar favicon tidak ada yang tertinggal
     * memakai bawaan browser. Kosong = ikon bawaan di public/.
     */
    public function iconLinksHtml(): string
    {
        $links = ['<link rel="manifest" href="'.e($this->manifestUrl()).'">'];

        if ($this->faviconUrl()) {
            $type = $this->faviconType() ? ' type="'.e($this->faviconType()).'"' : '';
            $links[] = '<link rel="icon" href="'.e($this->faviconUrl()).'"'.$type.'>';
            $links[] = '<link rel="icon" href="'.e($this->iconUrl(32)).'" sizes="32x32" type="image/png">';
            $links[] = '<link rel="icon" href="'.e($this->iconUrl(16)).'" sizes="16x16" type="image/png">';
        } elseif ($this->hasCustomIcon()) {
            $links[] = '<link rel="icon" href="'.e($this->iconUrl(32)).'" sizes="32x32" type="image/png">';
            $links[] = '<link rel="icon" href="'.e($this->iconUrl(16)).'" sizes="16x16" type="image/png">';
        } else {
            $links[] = '<link rel="icon" href="/favicon.ico" sizes="48x48">';
            $links[] = '<link rel="icon" href="/favicon.svg" type="image/svg+xml">';
            $links[] = '<link rel="icon" href="/favicon-32.png" sizes="32x32" type="image/png">';
            $links[] = '<link rel="icon" href="/favicon-16.png" sizes="16x16" type="image/png">';
        }

        $links[] = '<link rel="apple-touch-icon" href="'.e($this->iconUrl(180)).'">';

        return implode("\n    ", $links);
    }

    public function iconUrl(int $size, bool $maskable = false): string
    {
        if (! $this->hasCustomIcon()) {
            return match (true) {
                $maskable => '/images/maskable-512.png',
                $size >= 512 => '/images/icon-512.png',
                $size >= 192 => '/images/icon-192.png',
                $size >= 180 => '/apple-touch-icon.png',
                $size >= 32 => '/favicon-32.png',
                default => '/favicon-16.png',
            };
        }

        return url('/pwa-icon/'.$size.'.png').'?v='.$this->version().($maskable ? '&maskable=1' : '');
    }

    public function manifest(): array
    {
        $title = $this->title();

        return [
            'name' => $title === self::DEFAULT_TITLE
                ? 'Dikasir — Sistem Kasir untuk UMKM'
                : $title,
            'short_name' => $this->shortName(),
            'description' => self::DEFAULT_DESCRIPTION,
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => '#4f46e5',
            'orientation' => 'any',
            'icons' => [
                ['src' => $this->iconUrl(192), 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => $this->iconUrl(512), 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => $this->iconUrl(512, true), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ...($this->hasCustomIcon() ? [] : [
                    ['src' => '/favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml'],
                ]),
            ],
            'categories' => ['business', 'finance'],
            'lang' => 'id-ID',
        ];
    }

    /**
     * Render ikon PNG persegi dari favicon/logo custom memakai GD:
     * gambar dipaskan di tengah kanvas transparan (maskable diberi
     * padding aman). Null bila tidak ada ikon custom / GD tidak ada /
     * file tidak terbaca — pemanggil fallback ke ikon bawaan.
     */
    public function renderIconPng(int $size, bool $maskable = false): ?string
    {
        $source = $this->iconSourcePath();
        $file = $source ? $this->localFile($source) : null;

        if (! $file || ! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $image = @imagecreatefromstring((string) @file_get_contents($file));
        if ($image === false) {
            return null;
        }

        $canvas = imagecreatetruecolor($size, $size);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $size, $size, $transparent);
        imagealphablending($canvas, true);

        $srcW = imagesx($image);
        $srcH = imagesy($image);
        $box = $maskable ? (int) round($size * 0.8) : $size;
        $scale = min($box / max(1, $srcW), $box / max(1, $srcH));
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));
        imagecopyresampled(
            $canvas, $image,
            (int) (($size - $dstW) / 2), (int) (($size - $dstH) / 2),
            0, 0, $dstW, $dstH, $srcW, $srcH
        );

        ob_start();
        imagepng($canvas);
        $png = ob_get_clean();
        imagedestroy($image);
        imagedestroy($canvas);

        return $png === false ? null : $png;
    }

    private function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        try {
            if (! Schema::hasTable('settings')) {
                return $this->settings = [];
            }

            return $this->settings = Setting::query()
                ->whereNull('outlet_id')
                ->whereIn('key', ['website_title', 'web_logo', 'favicon'])
                ->pluck('value', 'key')
                ->all();
        } catch (\Throwable) {
            return $this->settings = [];
        }
    }

    private function settingPath(string $key): ?string
    {
        $value = $this->settings()[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function assetUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http') || str_starts_with($path, '/storage')) {
            return $path;
        }

        return asset('storage/'.ltrim($path, '/'));
    }

    private function localFile(string $path): ?string
    {
        $candidates = str_starts_with($path, '/storage')
            ? [public_path(ltrim($path, '/'))]
            : [
                Storage::disk('public')->path(ltrim($path, '/')),
                storage_path('app/public/'.ltrim($path, '/')),
                public_path('storage/'.ltrim($path, '/')),
            ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
