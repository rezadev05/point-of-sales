<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Support\AppIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Manifest PWA + ikon aplikasi dinamis dari Pengaturan Umum admin
 * (judul website, logo, favicon). Menggantikan manifest.json statis
 * agar nama/ikon PWA mengikuti admin tanpa build ulang; URL-nya
 * membawa ?v=<versi identitas> untuk cache-busting.
 */
class AppIdentityController extends Controller
{
    private const ICON_SIZES = [16, 32, 180, 192, 512];

    public function manifest(AppIdentity $identity): Response
    {
        return response(
            json_encode($identity->manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            200,
            [
                'Content-Type' => 'application/manifest+json',
                // Manifest harus selalu dicek ulang agar nama/ikon baru
                // dari admin cepat terbaca browser/PWA.
                'Cache-Control' => 'public, max-age=0, must-revalidate',
            ]
        );
    }

    public function icon(Request $request, AppIdentity $identity, int $size): Response
    {
        abort_unless(in_array($size, self::ICON_SIZES, true), 404);

        $maskable = $request->boolean('maskable');
        $png = $identity->renderIconPng($size, $maskable);

        if ($png === null) {
            // Belum ada ikon custom (atau GD/file tidak terbaca):
            // sajikan ikon bawaan dengan ukuran terdekat.
            $fallback = match (true) {
                $maskable => public_path('images/maskable-512.png'),
                $size >= 512 => public_path('images/icon-512.png'),
                $size >= 192 => public_path('images/icon-192.png'),
                $size >= 180 => public_path('apple-touch-icon.png'),
                $size >= 32 => public_path('favicon-32.png'),
                default => public_path('favicon-16.png'),
            };
            abort_unless(is_file($fallback), 404);
            $png = (string) file_get_contents($fallback);
        }

        return response($png, 200, [
            'Content-Type' => 'image/png',
            // URL ikon membawa ?v=<versi identitas>, aman di-cache lama;
            // ganti logo/favicon di admin mengubah versi = URL baru.
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
