<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Snapshot of one custom transaction field as applied to a transaction.
 * Name/type/mode/input/amount/sort order are copied at checkout, so later
 * renaming/hiding/reordering/deleting the field never changes old receipts.
 */
class TransactionAdjustment extends Model
{
    protected $fillable = [
        'transaction_id',
        'transaction_field_id',
        'field_name',
        'field_type',
        'value_mode',
        'input_value',
        'amount',
        'sort_order',
        'legacy_key',
        'masuk_pendapatan',
        'masuk_profit',
    ];

    protected $casts = [
        'input_value' => 'float',
        'amount' => 'integer',
        'sort_order' => 'integer',
        'masuk_pendapatan' => 'boolean',
        'masuk_profit' => 'boolean',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function field()
    {
        return $this->belongsTo(TransactionField::class, 'transaction_field_id');
    }
}
