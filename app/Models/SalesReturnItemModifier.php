<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesReturnItemModifier extends Model
{
    protected $fillable = [
        'sales_return_item_id',
        'transaction_detail_modifier_id',
        'modifier_id',
        'group_name',
        'name',
        'price_delta',
        'cost_delta',
        'qty_sold',
        'qty_returned_before',
        'qty_return',
        'subtotal',
        'tax_amount',
        'profit_reversal',
    ];

    protected $casts = [
        'sales_return_item_id' => 'integer',
        'transaction_detail_modifier_id' => 'integer',
        'modifier_id' => 'integer',
        'price_delta' => 'integer',
        'cost_delta' => 'integer',
        'qty_sold' => 'integer',
        'qty_returned_before' => 'float',
        'qty_return' => 'float',
        'subtotal' => 'integer',
        'tax_amount' => 'integer',
        'profit_reversal' => 'integer',
    ];

    public function salesReturnItem()
    {
        return $this->belongsTo(SalesReturnItem::class);
    }

    public function transactionDetailModifier()
    {
        return $this->belongsTo(TransactionDetailModifier::class);
    }
}
