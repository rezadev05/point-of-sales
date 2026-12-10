<?php

namespace App\Queries\SalesReturn;

use App\Enums\SalesReturnStatus;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\SalesReturnService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

class SalesReturnQuery
{
    public function __construct(
        private readonly SalesReturnService $salesReturnService,
    ) {}

    public function paginate(User $user, array $filters, int $perPage = 10): LengthAwarePaginator
    {
        return SalesReturn::query()
            ->with(['transaction:id,invoice,payment_method,payment_status', 'customer:id,name', 'cashier:id,name'])
            ->when(! $user->isSuperAdmin(), function (Builder $query) use ($user) {
                $query->whereHas('transaction', function (Builder $builder) use ($user) {
                    $builder->where('cashier_id', $user->id);
                });
            })
            ->when($filters['code'] ?? null, fn (Builder $query, $code) => $query->where('code', 'like', '%'.$code.'%'))
            ->when($filters['invoice'] ?? null, function (Builder $query, $invoice) {
                $query->whereHas('transaction', fn (Builder $builder) => $builder->where('invoice', 'like', '%'.$invoice.'%'));
            })
            ->when($filters['date_from'] ?? null, fn (Builder $query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($filters['return_type'] ?? null, fn (Builder $query, $returnType) => $query->where('return_type', $returnType))
            ->withCount('items')
            ->latest()
            ->paginate($perPage);
    }

    public function resolveAccessibleTransaction(User $user, int $transactionId): Transaction
    {
        $transaction = Transaction::query()
            ->with([
                'cashier:id,name',
                'customer:id,name',
                'receivable',
                'details.product:id,title,barcode,sku,buy_price,tax_type,tax_rate',
                'details.modifiers',
                'details.salesReturnItems.salesReturn:id,status',
                'details.salesReturnItems.modifiers',
                'adjustments',
            ])
            ->when(! $user->isSuperAdmin(), fn (Builder $query) => $query->where('cashier_id', $user->id))
            ->findOrFail($transactionId);

        abort_unless(
            Gate::forUser($user)->allows('create', [SalesReturn::class, $transaction]),
            404
        );

        return $transaction;
    }

    public function resolveAccessibleSalesReturn(User $user, int $salesReturnId): SalesReturn
    {
        $salesReturn = SalesReturn::query()
            ->with([
                'customer:id,name',
                'cashier:id,name',
                'transaction.cashier:id,name',
                'transaction.customer:id,name',
                'transaction.receivable',
                'transaction.details.product:id,title,barcode,sku,buy_price,tax_type,tax_rate',
                'transaction.details.modifiers',
                'transaction.details.salesReturnItems.salesReturn:id,status',
                'transaction.details.salesReturnItems.modifiers',
                'transaction.adjustments',
                'items.product:id,title,barcode,sku,buy_price',
                'items.modifiers',
                'items.transactionDetail',
            ])
            ->when(! $user->isSuperAdmin(), function (Builder $query) use ($user) {
                $query->whereHas('transaction', fn (Builder $builder) => $builder->where('cashier_id', $user->id));
            })
            ->findOrFail($salesReturnId);

        abort_unless(
            Gate::forUser($user)->allows('view', $salesReturn),
            404
        );

        return $salesReturn;
    }

    public function transformTransactionForEditor(Transaction $transaction, ?SalesReturn $salesReturn = null): array
    {
        $draftItems = collect($salesReturn?->items ?? [])
            ->keyBy('transaction_detail_id');

        return [
            'id' => $transaction->id,
            'invoice' => $transaction->invoice,
            'created_at' => $transaction->getRawOriginal('created_at')
                ? Carbon::parse($transaction->getRawOriginal('created_at'))->toISOString()
                : null,
            'cashier' => $transaction->cashier ? [
                'id' => $transaction->cashier->id,
                'name' => $transaction->cashier->name,
            ] : null,
            'customer' => $transaction->customer ? [
                'id' => $transaction->customer->id,
                'name' => $transaction->customer->name,
            ] : null,
            'grand_total' => (int) $transaction->grand_total,
            'payment_method' => $transaction->payment_method,
            'payment_status' => $transaction->payment_status?->value,
            'receivable' => $transaction->receivable ? [
                'id' => $transaction->receivable->id,
                'total' => (int) $transaction->receivable->total,
                'paid' => (int) $transaction->receivable->paid,
                'status' => $transaction->receivable->status?->value,
                'remaining' => (int) $transaction->receivable->remaining,
            ] : null,
            'details' => $transaction->details->map(function (TransactionDetail $detail) use ($draftItems) {
                $completedItems = $detail->salesReturnItems
                    ->filter(fn (SalesReturnItem $item) => $item->salesReturn?->status === SalesReturnStatus::Completed);
                $completedReturnedQty = (int) $completedItems->sum('qty_return');

                $draftItem = $draftItems->get($detail->id);
                $qtySold = (int) $detail->qty;
                $components = $this->salesReturnService->lineComponentBreakdown($detail);
                $draftModifiers = collect($draftItem?->modifiers ?? [])
                    ->keyBy('transaction_detail_modifier_id');

                return [
                    'id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'product' => $detail->product ? [
                        'id' => $detail->product->id,
                        'title' => $detail->product->title,
                        'barcode' => $detail->product->barcode,
                        'sku' => $detail->product->sku,
                    ] : null,
                    'qty' => $qtySold,
                    'price' => (int) $detail->price,
                    'returned_completed_qty' => $completedReturnedQty,
                    'remaining_returnable_qty' => max(0, $qtySold - $completedReturnedQty),
                    'product_total' => $components['product_total'],
                    'product_tax_allocation' => $components['product_tax_allocation'],
                    'modifiers' => collect($components['modifiers'])->map(function (array $component) use ($completedItems, $draftModifiers, $qtySold) {
                        $modifier = $component['modifier'];
                        $returnedCompletedQty = 0.0;
                        foreach ($completedItems as $completedItem) {
                            if ($completedItem->has_modifier_selection) {
                                $returnedCompletedQty += (float) $completedItem->modifiers
                                    ->where('transaction_detail_modifier_id', $modifier->id)
                                    ->sum('qty_return');
                            } else {
                                // Retur lama implisit proporsional qty produk.
                                $returnedCompletedQty += $component['qty'] * (int) $completedItem->qty_return / max(1, $qtySold);
                            }
                        }
                        $remaining = max(0, $component['qty'] - $returnedCompletedQty);

                        return [
                            'id' => $modifier->id,
                            'modifier_id' => $modifier->modifier_id,
                            'group_name' => $modifier->group_name,
                            'name' => $modifier->name,
                            'price_delta' => (int) $modifier->price_delta,
                            'cost_delta' => (int) ($modifier->cost_delta ?? 0),
                            'qty' => $component['qty'],
                            'total' => $component['total'],
                            'tax_allocation' => $component['tax_allocation'],
                            'returned_completed_qty' => $returnedCompletedQty,
                            'remaining_returnable_qty' => (int) floor($remaining + 0.0001),
                            'draft_qty_return' => (int) ($draftModifiers->get($modifier->id)?->qty_return ?? 0),
                        ];
                    })->values(),
                    'draft_item' => $draftItem ? [
                        'qty_return' => (int) $draftItem->qty_return,
                        'return_reason' => $draftItem->return_reason,
                        'restock_to_inventory' => (bool) $draftItem->restock_to_inventory,
                        'subtotal' => (int) $draftItem->subtotal,
                        'modifiers' => $draftItem->modifiers->map(fn ($modifier) => [
                            'transaction_detail_modifier_id' => $modifier->transaction_detail_modifier_id,
                            'qty_return' => (int) $modifier->qty_return,
                        ])->values(),
                    ] : null,
                ];
            })->values(),
        ];
    }

    public function transformSalesReturn(SalesReturn $salesReturn): array
    {
        return [
            'id' => $salesReturn->id,
            'code' => $salesReturn->code,
            'status' => $salesReturn->status?->value,
            'return_type' => $salesReturn->return_type?->value,
            'refund_amount' => (int) $salesReturn->refund_amount,
            'credited_amount' => (int) $salesReturn->credited_amount,
            'total_return_amount' => (int) $salesReturn->total_return_amount,
            'notes' => $salesReturn->notes,
            'created_at' => optional($salesReturn->created_at)?->toISOString(),
            'completed_at' => optional($salesReturn->completed_at)?->toISOString(),
            'cashier' => $salesReturn->cashier ? [
                'id' => $salesReturn->cashier->id,
                'name' => $salesReturn->cashier->name,
            ] : null,
            'customer' => $salesReturn->customer ? [
                'id' => $salesReturn->customer->id,
                'name' => $salesReturn->customer->name,
            ] : null,
            'transaction' => [
                'id' => $salesReturn->transaction?->id,
                'invoice' => $salesReturn->transaction?->invoice,
            ],
            'items' => $salesReturn->items->map(function (SalesReturnItem $item) {
                return [
                    'id' => $item->id,
                    'transaction_detail_id' => $item->transaction_detail_id,
                    'product' => $item->product ? [
                        'id' => $item->product->id,
                        'title' => $item->product->title,
                        'barcode' => $item->product->barcode,
                        'sku' => $item->product->sku,
                    ] : null,
                    'qty_sold' => (int) $item->qty_sold,
                    'qty_returned_before' => (int) $item->qty_returned_before,
                    'qty_return' => (int) $item->qty_return,
                    'unit_price' => (int) $item->unit_price,
                    'subtotal' => (int) $item->subtotal,
                    'return_reason' => $item->return_reason,
                    'restock_to_inventory' => (bool) $item->restock_to_inventory,
                    'product_subtotal' => (int) $item->product_subtotal,
                    'modifier_subtotal' => (int) $item->modifier_subtotal,
                    'tax_amount' => (int) $item->tax_amount,
                    'modifiers' => $item->modifiers->map(fn ($modifier) => [
                        'id' => $modifier->id,
                        'transaction_detail_modifier_id' => $modifier->transaction_detail_modifier_id,
                        'group_name' => $modifier->group_name,
                        'name' => $modifier->name,
                        'price_delta' => (int) $modifier->price_delta,
                        'cost_delta' => (int) $modifier->cost_delta,
                        'qty_sold' => (int) $modifier->qty_sold,
                        'qty_return' => (float) $modifier->qty_return,
                        'subtotal' => (int) $modifier->subtotal,
                        'tax_amount' => (int) $modifier->tax_amount,
                    ])->values(),
                ];
            })->values(),
        ];
    }

    public function transactionHasReturnableItems(Transaction $transaction): bool
    {
        $returnedModifierQtyMap = $this->salesReturnService
            ->getCompletedReturnedModifierQtyMap($transaction->id);

        return $transaction->details->contains(function (TransactionDetail $detail) use ($returnedModifierQtyMap) {
            $completedReturnedQty = (int) $detail->salesReturnItems
                ->filter(fn (SalesReturnItem $item) => $item->salesReturn?->status === SalesReturnStatus::Completed)
                ->sum('qty_return');

            if ($completedReturnedQty < (int) $detail->qty) {
                return true;
            }

            return $detail->modifiers->contains(function ($modifier) use ($returnedModifierQtyMap) {
                $returned = (float) ($returnedModifierQtyMap[$modifier->id] ?? 0);

                return $returned < max(1, (int) ($modifier->qty ?? 1)) - 0.0001;
            });
        });
    }
}
