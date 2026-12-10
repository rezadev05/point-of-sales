<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SalesReturnItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sales_return_id',
        'transaction_detail_id',
        'product_id',
        'qty_sold',
        'qty_returned_before',
        'qty_return',
        'unit_price',
        'subtotal',
        'return_reason',
        'restock_to_inventory',
        'has_modifier_selection',
        'product_subtotal',
        'modifier_subtotal',
        'tax_amount',
        'profit_reversal',
    ];

    protected $casts = [
        'sales_return_id' => 'integer',
        'transaction_detail_id' => 'integer',
        'product_id' => 'integer',
        'qty_sold' => 'integer',
        'qty_returned_before' => 'integer',
        'qty_return' => 'integer',
        'unit_price' => 'integer',
        'subtotal' => 'integer',
        'restock_to_inventory' => 'boolean',
        'has_modifier_selection' => 'boolean',
        'product_subtotal' => 'integer',
        'modifier_subtotal' => 'integer',
        'tax_amount' => 'integer',
        'profit_reversal' => 'integer',
    ];

    public function salesReturn()
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function transactionDetail()
    {
        return $this->belongsTo(TransactionDetail::class);
    }

    public function modifiers()
    {
        return $this->hasMany(SalesReturnItemModifier::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
