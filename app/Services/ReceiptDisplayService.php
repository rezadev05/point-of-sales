<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * Sumber kebenaran tampilan struk thermal (58mm/80mm sama, beda ukuran).
 *
 * Header sepenuhnya dari data outlet (logo, nama, alamat, telepon, email,
 * website/sosmed) — bukan teks header bebas dan bukan Profil Toko, supaya
 * nomor telepon hanya satu: yang ada di setting outlet. Di
 * dashboard/settings/printer hanya ada teks footer + toggle tampil/sembunyi
 * per elemen header dan barcode.
 */
class ReceiptDisplayService
{
    /** Toggle tampil/sembunyi: field form => key setting per outlet. */
    public const TOGGLES = [
        'receipt_show_logo' => 'Tampilkan logo outlet di struk',
        'receipt_show_outlet_name' => 'Tampilkan nama outlet di struk',
        'receipt_show_outlet_address' => 'Tampilkan alamat outlet di struk',
        'receipt_show_outlet_phone' => 'Tampilkan telepon outlet di struk',
        'receipt_show_outlet_email' => 'Tampilkan email outlet di struk',
        'receipt_show_outlet_website' => 'Tampilkan website/sosmed outlet di struk',
        'receipt_show_barcode' => 'Tampilkan barcode di struk',
    ];

    public static function receiptFields(): array
    {
        return ['receipt_footer_text', ...array_keys(self::TOGGLES)];
    }

    /** Data header struk dari outlet saja. */
    public function headerForOutlet(?Outlet $outlet): array
    {
        $logo = $outlet?->logo;
        if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
            $logo = asset('storage/'.ltrim($logo, '/'));
        }

        return [
            'name' => $outlet?->name ?: 'Dikasir',
            'logo' => $logo,
            'address' => $outlet?->address ?: '',
            'phone' => $outlet?->phone ?: '',
            'email' => $outlet?->email ?: '',
            'website' => $outlet?->website ?: '',
        ];
    }

    /** Nilai toggle per outlet, default semua tampil. */
    public function togglesForOutlet(?Outlet $outlet): array
    {
        $toggles = [];
        foreach (array_keys(self::TOGGLES) as $key) {
            $toggles[$key] = Schema::hasTable('settings')
                ? Setting::getBoolForOutlet($key, $outlet, true)
                : true;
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
            'showOutletName' => $toggles['receipt_show_outlet_name'],
            'showOutletAddress' => $toggles['receipt_show_outlet_address'],
            'showOutletPhone' => $toggles['receipt_show_outlet_phone'],
            'showOutletEmail' => $toggles['receipt_show_outlet_email'],
            'showOutletWebsite' => $toggles['receipt_show_outlet_website'],
            'showBarcode' => $toggles['receipt_show_barcode'],
            'outlet' => $this->headerForOutlet($outlet),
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
