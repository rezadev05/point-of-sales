<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Admin-managed custom checkout column.
 *
 * type:       add (penambahan) | subtract (pengurangan)
 * value_mode: nominal (Rp only) | percent (% only) | both (Rp/% toggle)
 * is_visible: hidden fields are not rendered at checkout and are rejected
 *             server-side if a tampered request tries to use them.
 * sort_order: admin moves columns up/down; checkout inputs and receipt
 *             snapshot lines follow this order.
 * legacy_key: 'discount' (Diskon) / 'tax' (Pajak) for the two default
 *             columns seeded like the old POS; null for extra columns.
 *             These are additional columns on top of the existing manual
 *             discount and automatic PPN: each amount is counted once,
 *             in custom_reducing_total/custom_additive_total + snapshot,
 *             never folded into transactions.discount/tax_total.
 */
class TransactionField extends Model
{
    public const TYPE_ADD = 'add';

    public const TYPE_SUBTRACT = 'subtract';

    public const MODE_NOMINAL = 'nominal';

    public const MODE_PERCENT = 'percent';

    public const MODE_BOTH = 'both';

    protected $fillable = [
        'name',
        'type',
        'value_mode',
        'is_visible',
        'sort_order',
        'legacy_key',
        'masuk_pendapatan',
        'masuk_profit',
    ];

    protected $casts = [
        'is_visible' => 'boolean',
        'sort_order' => 'integer',
        'masuk_pendapatan' => 'boolean',
        'masuk_profit' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $field): void {
            $field->masuk_pendapatan ??= true;
            $field->masuk_profit ??= $field->type === self::TYPE_SUBTRACT;
        });
    }

    public function adjustments()
    {
        return $this->hasMany(TransactionAdjustment::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_visible', true);
    }

    /** Whether the cashier may submit this field in the given mode. */
    public function allowsMode(string $mode): bool
    {
        return $this->value_mode === self::MODE_BOTH
            || $this->value_mode === $mode;
    }

    public function defaultMode(): string
    {
        if ($this->value_mode !== self::MODE_BOTH) {
            return $this->value_mode;
        }

        // Like the old POS: Pajak defaults to percent, others to nominal.
        return $this->legacy_key === 'tax' ? self::MODE_PERCENT : self::MODE_NOMINAL;
    }
}
