<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use App\Support\Timezone;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber kebenaran tampilan struk thermal (58mm/80mm sama, beda ukuran).
 *
 * Header (nama, alamat, telepon, email, website/sosmed) dari OUTLET
 * transaksi/aktif — bukan teks header bebas — supaya nomor telepon hanya
 * satu: nomor outlet. Pengecualian: logo dari identitas toko / logo web
 * (Profil Toko), dan website/sosmed jatuh ke "Website / Sosial Media"
 * Profil Toko per outlet bila field Website/Sosmed outlet kosong (di
 * situlah akun sosmed selama ini diisi, jadi tanpa fallback ini sosmed
 * tidak muncul di permukaan mana pun). Field outlet lain yang kosong
 * dibiarkan kosong agar tidak tampil dobel/menyesatkan; nama selalu ada
 * karena nama outlet wajib. Di dashboard/settings/printer hanya ada teks
 * footer + toggle tampil/sembunyi per elemen header dan barcode.
 */
class ReceiptDisplayService
{
    /** Toggle tampil/sembunyi: field form => key setting per outlet. */
    public const TOGGLES = [
        'receipt_show_logo' => 'Tampilkan logo toko di struk',
        'receipt_show_store_name' => 'Tampilkan nama outlet di struk',
        'receipt_show_store_address' => 'Tampilkan alamat outlet di struk',
        'receipt_show_store_phone' => 'Tampilkan telepon outlet di struk',
        'receipt_show_store_email' => 'Tampilkan email outlet di struk',
        'receipt_show_store_website' => 'Tampilkan website/sosmed outlet di struk',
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
     * Data header dari outlet; logo dari Profil Toko/logo web dan
     * website/sosmed fallback ke Profil Toko per outlet bila outlet kosong.
     * Tanpa outlet sama sekali, nama jatuh ke Profil Toko/'Dikasir' supaya
     * header tidak kosong, field lain tetap kosong (bukan data toko).
     */
    public function outletHeaderForOutlet(?Outlet $outlet): array
    {
        $logo = null;
        if (Schema::hasTable('settings')) {
            // Logo identitas toko; fallback logo web bila logo toko kosong.
            $logo = Setting::getForOutlet('store_logo', $outlet) ?: Setting::get('web_logo');
            if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
                $logo = asset('storage/'.ltrim($logo, '/'));
            }
        }

        if (! $outlet) {
            $name = Schema::hasTable('settings')
                ? (Setting::get('store_name', 'Dikasir') ?: 'Dikasir')
                : 'Dikasir';

            return [
                'name' => $name,
                'logo' => $logo,
                'address' => '',
                'phone' => '',
                'email' => '',
                'website' => '',
            ];
        }

        // Sosmed: field outlet menang; kosong = ambil Website/Sosial Media
        // Profil Toko per outlet (fallback global bila per outlet kosong).
        $website = trim((string) ($outlet->website ?? ''));
        if ($website === '' && Schema::hasTable('settings')) {
            $website = trim((string) Setting::getForOutlet('store_website', $outlet, ''));
        }

        return [
            'name' => trim((string) $outlet->name) ?: 'Dikasir',
            'logo' => $logo,
            'address' => trim((string) ($outlet->address ?? '')),
            'phone' => trim((string) ($outlet->phone ?? '')),
            'email' => trim((string) ($outlet->email ?? '')),
            'website' => $website,
        ];
    }

    /** @deprecated Pakai outletHeaderForOutlet(); dipertahankan untuk pemanggil lama. */
    public function storeHeaderForOutlet(?Outlet $outlet): array
    {
        return $this->outletHeaderForOutlet($outlet);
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
            // sudah diatur dengan kunci lama tetap berlaku.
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
            'timezone' => self::timezone(),
            // 'store' dipertahankan sebagai alias payload lama; isinya header outlet.
            'store' => $this->outletHeaderForOutlet($outlet),
            'outlet' => $this->outletHeaderForOutlet($outlet),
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
