<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerVoucher extends Model
{
    use HasFactory;

    public const TYPE_FIXED_AMOUNT = 'fixed_amount';

    public const TYPE_PERCENTAGE = 'percentage';

    /** Terkunci untuk satu member (customer_id wajib). */
    public const SCOPE_SPECIFIC_MEMBER = 'specific_member';

    /** Bisa digunakan member siapapun (customer_id null, sekali pakai global). */
    public const SCOPE_ANY_MEMBER = 'any_member';

    protected $attributes = [
        'member_scope' => self::SCOPE_SPECIFIC_MEMBER,
    ];

    protected $fillable = [
        'customer_id',
        'member_scope',
        'outlet_id',
        'code',
        'name',
        'discount_type',
        'discount_value',
        'minimum_order',
        'is_active',
        'is_used',
        'starts_at',
        'expires_at',
        'used_at',
        'used_transaction_id',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'outlet_id' => 'integer',
        'discount_value' => 'float',
        'minimum_order' => 'integer',
        'is_active' => 'boolean',
        'is_used' => 'boolean',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'used_transaction_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function usedTransaction()
    {
        return $this->belongsTo(Transaction::class, 'used_transaction_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isSpecificMember(): bool
    {
        return $this->member_scope !== self::SCOPE_ANY_MEMBER;
    }

    public function isAnyMember(): bool
    {
        return $this->member_scope === self::SCOPE_ANY_MEMBER;
    }

    /**
     * Voucher yang terlihat/berhak untuk customer ini: voucher terkunci
     * miliknya, ditambah voucher any_member hanya bila ia member loyalty.
     * Voucher terkunci milik customer non-member tetap terlihat
     * (perilaku lama dipertahankan).
     */
    public function scopeVisibleToCustomer($query, Customer $customer)
    {
        return $query->where(function ($builder) use ($customer) {
            $builder->where(function ($specific) use ($customer) {
                $specific->where('customer_id', $customer->id)
                    ->where(function ($scope) {
                        $scope->where('member_scope', self::SCOPE_SPECIFIC_MEMBER)
                            ->orWhereNull('member_scope');
                    });
            });

            if ($customer->is_loyalty_member) {
                $builder->orWhere('member_scope', self::SCOPE_ANY_MEMBER);
            }
        });
    }

    public function currentStatusLabel(): string
    {
        if ($this->is_used) {
            return 'used';
        }

        if (! $this->is_active) {
            return 'inactive';
        }

        if ($this->starts_at && $this->starts_at->isFuture()) {
            return 'scheduled';
        }

        if ($this->expires_at && $this->expires_at->isPast()) {
            return 'expired';
        }

        return 'active';
    }
}
