<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use App\Support\Timezone;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber kebenaran tampilan struk thermal (58mm/80mm sama, beda ukuran).
 *
 * Semua konten header (logo, nama, alamat, telepon, email,
 * website/sosmed) berasal dari Profil Toko/identitas toko per outlet
 * transaksi/aktif — bukan data operasional outlet dan bukan teks header
 * bebas — supaya nomor telepon hanya satu: nomor toko. Di
 * dashboard/settings/printer hanya ada teks footer + toggle
 * tampil/sembunyi per elemen header dan barcode.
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

    /**
     * Zona waktu global untuk format tanggal struk/invoice/resi.
     * Setting global 'timezone' (default Asia/Jakarta) via App\Support\Timezone.
     */
    public static function timezone(): string
    {
        // Helper global child A: setting 'timezone', default Asia/Jakarta.
        return Timezone::current();
    }

    /**
     * Data header dari Profil Toko/identitas toko per outlet.
     * Outlet hanya menentukan profil toko mana yang dipakai; nama,
     * alamat, telepon, email, website/sosmed, dan logo tidak diambil
     * dari data operasional outlet.
     */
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

        // Header struk murni Profil Toko; logo web Pengaturan Umum
        // tidak dipakai sebagai fallback struk.
        $logo = Setting::getForOutlet('store_logo', $outlet);
        if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
            $logo = asset('storage/'.ltrim($logo, '/'));
        }

        return [
            'name' => trim((string) Setting::getForOutlet('store_name', $outlet, 'Dikasir')) ?: 'Dikasir',
            'logo' => $logo,
            'address' => trim((string) Setting::getForOutlet('store_address', $outlet, '')),
            'phone' => trim((string) Setting::getForOutlet('store_phone', $outlet, '')),
            'email' => trim((string) Setting::getForOutlet('store_email', $outlet, '')),
            'website' => trim((string) Setting::getForOutlet('store_website', $outlet, '')),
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
            $toggles[$key] = Setting::getBoolForOutlet($key, $outlet, true);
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
            'timezone' => self::timezone(),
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
