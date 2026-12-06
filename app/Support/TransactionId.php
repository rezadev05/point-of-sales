<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Transaction;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Generator ID/invoice transaksi.
 *
 * Format lama dipertahankan: `{prefix}-{10 karakter acak kapital}`
 * dengan prefix bawaan `TRX` (mis. TRX-AB12CD34EF). Admin dapat
 * mengganti prefix lewat setting global `transaction_id_prefix`;
 * hanya transaksi baru yang memakai prefix baru.
 */
class TransactionId
{
    public const DEFAULT_PREFIX = 'TRX';

    /** Huruf/angka di awal, lalu huruf/angka/-/_ , maks 12 karakter. */
    public const PREFIX_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,11}$/';

    public static function isValidPrefix(?string $prefix): bool
    {
        return $prefix !== null
            && preg_match(static::PREFIX_PATTERN, static::normalize($prefix)) === 1;
    }

    /** Rapikan input admin: trim dan buang pemisah di ujung. */
    public static function normalize(?string $prefix): string
    {
        return rtrim(trim((string) $prefix), '-_');
    }

    /** Prefix efektif; kosong/tidak valid kembali ke format lama. */
    public static function prefix(?string $configured = null): string
    {
        if ($configured === null && Schema::hasTable('settings')) {
            $value = Setting::get('transaction_id_prefix');
            $configured = is_string($value) ? $value : null;
        }

        if ($configured !== null && static::isValidPrefix($configured)) {
            return static::normalize($configured);
        }

        return static::DEFAULT_PREFIX;
    }

    /**
     * Buat ID unik. Kolom invoice belum punya unique index (data lama
     * mungkin duplikat), jadi keunikan dijaga dengan cek eksistensi
     * dan percobaan ulang; suffix acak diperpanjang bila terus bentrok.
     */
    public static function generate(): string
    {
        $prefix = static::prefix();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $prefix.'-'.strtoupper(Str::random(10));
            if (! Transaction::query()->where('invoice', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.'-'.strtoupper(Str::random(16));
    }
}
