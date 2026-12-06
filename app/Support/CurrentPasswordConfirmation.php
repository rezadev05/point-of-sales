<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Konfirmasi password lewat popup dialog di halaman yang sama untuk aksi
 * web yang sensitif.
 *
 * Password benar sekali membuka sesi konfirmasi selama 30 menit: waktu
 * konfirmasi dicatat di sesi (auth.password_confirmed_at), sehingga aksi
 * sensitif berikutnya dalam 30 menit langsung jalan tanpa popup dan
 * tanpa current_password. Lewat 30 menit popup muncul lagi. Password
 * salah tidak memperpanjang sesi. Password tidak pernah disimpan/dilog.
 */
class CurrentPasswordConfirmation
{
    public const TIMEOUT_SECONDS = 1800;

    public const SESSION_KEY = 'auth.password_confirmed_at';

    public static function isFresh(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        return $confirmedAt > 0
            && (now()->getTimestamp() - $confirmedAt) <= self::TIMEOUT_SECONDS;
    }

    public static function freshUntil(Request $request): ?string
    {
        if (! self::isFresh($request)) {
            return null;
        }

        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        return now()->setTimestamp($confirmedAt + self::TIMEOUT_SECONDS)->toISOString();
    }

    public static function markConfirmed(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, now()->getTimestamp());
        }
    }

    /**
     * Validasi untuk aksi berbentuk tombol (hapus, toggle, konfirmasi
     * pembayaran, force close shift, urutan rekening).
     */
    public static function validate(Request $request): void
    {
        if (self::isFresh($request) && ! $request->filled('current_password')) {
            return;
        }

        $request->validate(self::rules(), self::messages());

        self::markConfirmed($request);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return ['current_password' => ['required', 'current_password']];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'current_password.required' => 'Password konfirmasi wajib diisi.',
            'current_password.current_password' => 'Password yang dimasukkan salah.',
        ];
    }
}
