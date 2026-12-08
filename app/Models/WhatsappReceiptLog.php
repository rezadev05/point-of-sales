<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappReceiptLog extends Model
{
    public const TYPE_AUTOMATIC = 'automatic';

    public const TYPE_MANUAL = 'manual';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'transaction_id',
        'outlet_id',
        'customer_id',
        'target_phone',
        'type',
        'status',
        'message',
        'response',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
