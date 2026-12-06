<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber kebenaran tampilan struk thermal (58mm/80mm sama, beda ukuran).
 *
 * Header sepenuhnya dari identitas toko / Profil Toko (logo, nama, alamat,
 * telepon, email, website/sosmed) — bukan teks header bebas dan bukan data
 * outlet, supaya nomor telepon hanya satu: yang ada di Profil Toko. Di
 * dashboard/settings/printer hanya ada teks footer + toggle tampil/sembunyi
 * per elemen header dan barcode.
 */
class ReceiptDisplayService
{
    /** Toggle tampil/sembunyi: field form => key setting per outlet. */
    public const TOGGLES = [
        'receipt_show_logo' => 'Tampilkan logo toko di struk',
        'receipt_show_store_name' => 'Tampilkan nama toko di struk',
        'receipt_show_store_address' => 'Tampilkan alamat toko di struk',
        'receipt_show_store_phone' => 'Tampilkan telepon toko di struk',
        'receipt_show_store_email' => 'Tampilkan email toko di struk',
        'receipt_show_store_website' => 'Tampilkan website/sosmed toko di struk',
        'receipt_show_barcode' => 'Tampilkan barcode di struk',
    ];

    public static function receiptFields(): array
    {
        return ['receipt_footer_text', ...array_keys(self::TOGGLES)];
    }

    /** Data header struk dari identitas toko (Profil Toko) saja. */
    public function storeHeaderForOutlet(?Outlet $outlet): array
    {
        if (! Schema::hasTable('settings')) {
            return [
                'name' => 'Dikasir',
                'logo' => null,
                'address' => '',
                'phone' => '',
                'email' => '',
                'website' => '',
            ];
        }

        $logo = Setting::getForOutlet('store_logo', $outlet);
        if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
            $logo = asset('storage/'.ltrim($logo, '/'));
        }

        return [
            'name' => Setting::getForOutlet('store_name', $outlet, 'Dikasir') ?: 'Dikasir',
            'logo' => $logo,
            'address' => Setting::getForOutlet('store_address', $outlet, '') ?: '',
            'phone' => Setting::getForOutlet('store_phone', $outlet, '') ?: '',
            'email' => Setting::getForOutlet('store_email', $outlet, '') ?: '',
            'website' => Setting::getForOutlet('store_website', $outlet, '') ?: '',
        ];
    }

    /** Nilai toggle per outlet, default semua tampil. */
    public function togglesForOutlet(?Outlet $outlet): array
    {
        $toggles = [];
        foreach (array_keys(self::TOGGLES) as $key) {
            if (! Schema::hasTable('settings')) {
                $toggles[$key] = true;

                continue;
            }
            // Fallback kunci lama receipt_show_outlet_* agar toggle yang
            // sudah diatur sebelum koreksi identitas toko tetap berlaku.
            $legacyKey = str_replace('receipt_show_store_', 'receipt_show_outlet_', $key);
            $default = $legacyKey !== $key
                ? Setting::getBoolForOutlet($legacyKey, $outlet, true)
                : true;
            $toggles[$key] = Setting::getBoolForOutlet($key, $outlet, $default);
        }

        return $toggles;
    }

    public function footerTextForOutlet(?Outlet $outlet): string
    {
        return Schema::hasTable('settings')
            ? (string) Setting::getForOutlet('receipt_footer_text', $outlet, '')
            : '';
    }

    /** Payload snake_case untuk halaman/API settings printer. */
    public function settingsForOutlet(?Outlet $outlet): array
    {
        return [
            'receipt_footer_text' => $this->footerTextForOutlet($outlet),
            ...$this->togglesForOutlet($outlet),
        ];
    }

    /** Payload camelCase untuk shared props Inertia / komponen struk. */
    public function sharedForOutlet(?Outlet $outlet): array
    {
        $toggles = $this->togglesForOutlet($outlet);

        return [
            'footerText' => $this->footerTextForOutlet($outlet),
            'showLogo' => $toggles['receipt_show_logo'],
            'showStoreName' => $toggles['receipt_show_store_name'],
            'showStoreAddress' => $toggles['receipt_show_store_address'],
            'showStorePhone' => $toggles['receipt_show_store_phone'],
            'showStoreEmail' => $toggles['receipt_show_store_email'],
            'showStoreWebsite' => $toggles['receipt_show_store_website'],
            'showBarcode' => $toggles['receipt_show_barcode'],
            'store' => $this->storeHeaderForOutlet($outlet),
        ];
    }

    /**
     * Simpan field tampilan struk dari payload tervalidasi.
     * receipt_header_text lama sengaja tidak lagi diterima/dipakai.
     */
    public function saveSettings(array $validated, ?Outlet $outlet): void
    {
        Setting::setForOutlet(
            'receipt_footer_text',
            $validated['receipt_footer_text'] ?? null,
            $outlet,
            'Teks footer struk'
        );

        foreach (self::TOGGLES as $key => $description) {
            Setting::setForOutlet(
                $key,
                ($validated[$key] ?? true) ? '1' : '0',
                $outlet,
                $description
            );
        }
    }

    public static function hasReceiptFields(array $validated): bool
    {
        foreach (self::receiptFields() as $field) {
            if (array_key_exists($field, $validated)) {
                return true;
            }
        }

        return false;
    }
}
