<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\Schema;

/**
 * Zona waktu tampilan aplikasi (setting global `timezone`).
 *
 * Timestamp database TIDAK diubah: tetap mengikuti timezone aplikasi
 * yang sudah ada (config/app.php, default UTC). Helper ini hanya
 * mengonversi instant yang sama ke zona terpilih untuk tampilan
 * (struk, invoice, header, resource API) dan untuk "sekarang" lokal.
 * Data lama tidak dimigrasi/digeser.
 */
class Timezone
{
    public const DEFAULT = 'Asia/Jakarta';

    /** Pilihan utama Indonesia; validasi menerima semua zona PHP. */
    public const INDONESIA = [
        'Asia/Jakarta',
        'Asia/Pontianak',
        'Asia/Makassar',
        'Asia/Jayapura',
    ];

    public static function isValid(?string $timezone): bool
    {
        return $timezone !== null
            && $timezone !== ''
            && in_array($timezone, timezone_identifiers_list(), true);
    }

    /** Semua pilihan zona waktu PHP untuk dropdown admin. */
    public static function choices(): array
    {
        return timezone_identifiers_list();
    }

    /**
     * Zona efektif: setting admin bila valid; bila belum diatur pakai
     * config app bila sudah zona Indonesia, selain itu Asia/Jakarta.
     */
    public static function current(?string $configured = null): string
    {
        if ($configured === null && Schema::hasTable('settings')) {
            $value = Setting::get('timezone');
            $configured = is_string($value) ? $value : null;
        }

        if (static::isValid($configured)) {
            return $configured;
        }

        $appTimezone = config('app.timezone');
        if (is_string($appTimezone) && in_array($appTimezone, static::INDONESIA, true)) {
            return $appTimezone;
        }

        return static::DEFAULT;
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(static::current());
    }

    /** Konversi instant ke zona terpilih tanpa mengubah nilai aslinya. */
    public static function convert(DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = $value instanceof CarbonInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse((string) $value);

        return $date->setTimezone(static::current());
    }

    public static function format(
        DateTimeInterface|string|null $value,
        string $format = 'd/m/Y H:i',
    ): string {
        return static::convert($value)?->format($format) ?? '';
    }
}
