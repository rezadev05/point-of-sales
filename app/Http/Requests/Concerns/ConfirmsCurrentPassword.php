<?php

namespace App\Http\Requests\Concerns;

use App\Support\CurrentPasswordConfirmation;

/**
 * Konfirmasi password lewat popup dialog di halaman yang sama.
 *
 * Aksi web yang sensitif mengirim current_password bersama payload aksi
 * dalam satu request, jadi tidak ada redirect ke halaman confirm password
 * yang membuang payload. Password benar membuka sesi konfirmasi 30
 * menit; selama sesi itu berlaku aksi berikutnya tidak meminta password
 * lagi. Jalur API tidak memakai trait ini (tetap api_step_up), karena
 * rule hanya aktif pada route web yang disebutkan.
 */
trait ConfirmsCurrentPassword
{
    /** @var array<int, string> */
    protected array $currentPasswordRouteNames = [];

    /**
     * @param  array<int, string>  $webRouteNames
     * @return array<string, array<int, string>>
     */
    protected function currentPasswordRules(array $webRouteNames): array
    {
        $this->currentPasswordRouteNames = $webRouteNames;

        if (! $this->routeIs(...$webRouteNames)) {
            return [];
        }

        if (CurrentPasswordConfirmation::isFresh($this) && ! $this->filled('current_password')) {
            return [];
        }

        return CurrentPasswordConfirmation::rules();
    }

    /**
     * @return array<string, string>
     */
    protected function currentPasswordMessages(): array
    {
        return CurrentPasswordConfirmation::messages();
    }

    protected function passedValidation(): void
    {
        if ($this->currentPasswordRouteNames !== []
            && $this->routeIs(...$this->currentPasswordRouteNames)
            && $this->filled('current_password')) {
            CurrentPasswordConfirmation::markConfirmed($this);
        }
    }

    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        if ($key === null) {
            // Password konfirmasi tidak pernah diteruskan ke
            // penyimpanan/audit.
            unset($validated['current_password']);
        }

        return $validated;
    }
}
