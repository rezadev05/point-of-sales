<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuickCashNominal extends Model
{
    use HasFactory;

    /** Nominal cepat bawaan, hanya di-seed bila tabel masih kosong. */
    public const DEFAULT_AMOUNTS = [10000, 20000, 50000, 100000];

    protected $fillable = [
        'amount',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Daftar nominal aktif terurut untuk tombol nominal cepat POS. */
    public static function activeAmounts(): array
    {
        return static::query()
            ->active()
            ->ordered()
            ->pluck('amount')
            ->map(fn ($amount) => (int) $amount)
            ->values()
            ->all();
    }
}
