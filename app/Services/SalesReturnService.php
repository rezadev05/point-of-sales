<?php

namespace App\Services;

use App\Data\SalesReturn\CreateSalesReturnData;
use App\Data\SalesReturn\CreateSalesReturnItemData;
use App\Enums\PaymentStatus;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function __construct(
        private readonly ProfitCalculator $profitCalculator,
        private readonly FinancialFlowService $financialFlowService,
        private readonly TaxService $taxService,
    ) {}

    public function prepareDraftPayload(Transaction $transaction, CreateSalesReturnData $data, ?int $excludeSalesReturnId = null): array
    {
        $transaction->loadMissing(['details.modifiers', 'details.product', 'adjustments', 'receivable']);
        $details = $transaction->details->keyBy('id');
        $returnedQtyMap = $this->getCompletedReturnedQtyMap($transaction->id, $excludeSalesReturnId);
        $returnedModifierQtyMap = $this->getCompletedReturnedModifierQtyMap($transaction->id, $excludeSalesReturnId);
        $discountAllocations = $this->discountAllocationsByDetail($transaction);

        $returnType = $data->returnType;

        if (! $transaction->customer_id) {
            $returnType = 'refund_cash';
        }

        $items = collect($data->items)
            ->map(function (CreateSalesReturnItemData $item) use ($details, $returnedQtyMap, $returnedModifierQtyMap, $discountAllocations) {
                $detail = $details->get($item->transactionDetailId);

                if (! $detail) {
                    throw ValidationException::withMessages([
                        'items' => 'Ada item retur yang tidak cocok dengan transaksi asal.',
                    ]);
                }

                // Pilihan modifier digabung per modifier; modifier yang
                // bukan milik baris ini ditolak dengan pesan jelas.
                $modifierChoices = [];
                foreach ($item->modifiers as $choice) {
                    $modifierId = (int) $choice['transaction_detail_modifier_id'];
                    $qtyChoice = (int) $choice['qty_return'];
                    if ($qtyChoice < 0) {
                        throw ValidationException::withMessages([
                            'items' => 'Qty retur modifier tidak boleh negatif.',
                        ]);
                    }
                    $modifierChoices[$modifierId] = ($modifierChoices[$modifierId] ?? 0) + $qtyChoice;
                }

                $detailModifiers = $detail->modifiers->keyBy('id');
                foreach (array_keys($modifierChoices) as $modifierId) {
                    if (! $detailModifiers->has($modifierId)) {
                        throw ValidationException::withMessages([
                            'items' => 'Ada modifier retur yang tidak cocok dengan produk pada transaksi asal.',
                        ]);
                    }
                }

                $qtyReturn = $item->qtyReturn;
                $modifierQtyTotal = array_sum($modifierChoices);

                if ($qtyReturn < 0) {
                    throw ValidationException::withMessages([
                        'items' => 'Qty retur produk tidak boleh negatif.',
                    ]);
                }

                if ($qtyReturn < 1 && $modifierQtyTotal < 1) {
                    return null;
                }

                $qtyReturnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                $remainingQty = (int) $detail->qty - $qtyReturnedBefore;

                if ($qtyReturn > $remainingQty) {
                    throw ValidationException::withMessages([
                        'items' => 'Qty retur melebihi sisa qty yang bisa diretur.',
                    ]);
                }

                if (blank($item->returnReason)) {
                    throw ValidationException::withMessages([
                        'items' => 'Alasan retur wajib diisi untuk setiap item yang diretur.',
                    ]);
                }

                $components = $this->lineComponentBreakdown(
                    $detail,
                    $discountAllocations[$detail->id] ?? 0,
                );
                $qtySold = max(1, (int) $detail->qty);

                // Komponen produk: nilai produk baris (total baris
                // dikurangi seluruh modifier) dibagi qty produk,
                // kumulatif terhadap retur selesai sebelumnya.
                $productSubtotal = $this->cumulativeIncrement(
                    $components['product_total'],
                    $qtyReturnedBefore,
                    $qtyReturn,
                    $qtySold,
                );
                $productTax = $this->cumulativeIncrement(
                    $components['product_tax_allocation'],
                    $qtyReturnedBefore,
                    $qtyReturn,
                    $qtySold,
                );
                $productProfitReversal = $this->cumulativeIncrement(
                    $components['product_profit_total'],
                    $qtyReturnedBefore,
                    $qtyReturn,
                    $qtySold,
                );

                $modifierRows = [];
                $modifierSubtotal = 0;
                $modifierTax = 0;
                $modifierProfitReversal = 0;

                foreach ($components['modifiers'] as $component) {
                    $modifier = $component['modifier'];
                    $qtyChoice = (int) ($modifierChoices[$modifier->id] ?? 0);
                    if ($qtyChoice < 1) {
                        continue;
                    }

                    $returnedBefore = (float) ($returnedModifierQtyMap[$modifier->id] ?? 0);
                    $remaining = $component['qty'] - $returnedBefore;
                    if ($qtyChoice > $remaining + 0.0001) {
                        throw ValidationException::withMessages([
                            'items' => "Qty retur modifier {$modifier->name} melebihi sisa yang bisa diretur (".max(0, (int) floor($remaining)).').',
                        ]);
                    }

                    $subtotal = $this->cumulativeIncrement(
                        $component['total'],
                        $returnedBefore,
                        $qtyChoice,
                        $component['qty'],
                    );
                    $tax = $this->cumulativeIncrement(
                        $component['tax_allocation'],
                        $returnedBefore,
                        $qtyChoice,
                        $component['qty'],
                    );
                    $profitReversal = $this->cumulativeIncrement(
                        $component['profit_total'],
                        $returnedBefore,
                        $qtyChoice,
                        $component['qty'],
                    );

                    $modifierSubtotal += $subtotal;
                    $modifierTax += $tax;
                    $modifierProfitReversal += $profitReversal;
                    $modifierRows[] = [
                        'transaction_detail_modifier_id' => $modifier->id,
                        'modifier_id' => $modifier->modifier_id,
                        'group_name' => $modifier->group_name,
                        'name' => $modifier->name,
                        'price_delta' => (int) $modifier->price_delta,
                        'cost_delta' => (int) ($modifier->cost_delta ?? 0),
                        'qty_sold' => $component['qty'],
                        'qty_returned_before' => $returnedBefore,
                        'qty_return' => $qtyChoice,
                        'subtotal' => $subtotal,
                        'tax_amount' => $tax,
                        'profit_reversal' => $profitReversal,
                    ];
                }

                $taxAmount = $productTax + $modifierTax;

                return [
                    'transaction_detail_id' => $detail->id,
                    'product_id' => $detail->product_id,
                    'qty_sold' => (int) $detail->qty,
                    'qty_returned_before' => $qtyReturnedBefore,
                    'qty_return' => $qtyReturn,
                    'unit_price' => (int) round($components['product_total'] / $qtySold),
                    'subtotal' => $productSubtotal + $modifierSubtotal + $taxAmount,
                    'return_reason' => trim($item->returnReason),
                    // Modifier tidak menambah stok produk.
                    'restock_to_inventory' => $qtyReturn > 0 && $item->restockToInventory,
                    'has_modifier_selection' => true,
                    'product_subtotal' => $productSubtotal,
                    'modifier_subtotal' => $modifierSubtotal,
                    'tax_amount' => $taxAmount,
                    'profit_reversal' => $productProfitReversal + $modifierProfitReversal,
                    'modifiers' => $modifierRows,
                ];
            })
            ->filter()
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Pilih minimal satu produk atau modifier retur dengan qty lebih dari 0.',
            ]);
        }

        $totalReturnAmount = (int) $items->sum('subtotal');
        $settlement = $this->calculateSettlement($transaction, $totalReturnAmount, $returnType);

        return [
            'return_type' => $settlement['return_type'],
            'notes' => $data->notes,
            'refund_amount' => $settlement['refund_amount'],
            'credited_amount' => $settlement['credited_amount'],
            'total_return_amount' => $totalReturnAmount,
            'items' => $items->all(),
        ];
    }

    /**
     * Rincian komponen satu baris transaksi: nilai produk, nilai tiap
     * modifier, alokasi PPN exclusive (di luar harga baris, ikut
     * direfund), dan profit tiap komponen. PPN inclusive dan alokasi
     * potongan (manual/voucher/poin/kolom pengurang) dibagi
     * proporsional nilai komponen, sama seperti profit baris utuh.
     *
     * @return array{product_total:int, product_tax_allocation:int, product_profit_total:int, modifiers:array<int, array{modifier:mixed, qty:int, total:int, tax_allocation:int, profit_total:int}>}
     */
    public function lineComponentBreakdown(TransactionDetail $detail, int $discountAllocation = 0): array
    {
        $detail->loadMissing(['modifiers', 'product']);
        $lineTotal = (int) $detail->price;
        $modifiers = $detail->modifiers->sortBy('id')->values();

        $modifierTotals = $modifiers->map(
            fn ($modifier) => (int) $modifier->price_delta * max(1, (int) ($modifier->qty ?? 1))
        )->all();
        $productTotal = $lineTotal - array_sum($modifierTotals);

        $weights = array_map(fn ($value) => max(0, (int) $value), [$productTotal, ...$modifierTotals]);

        $taxType = $detail->tax_type ?? $detail->product?->tax_type ?? 'exclusive';
        $exclusiveTax = 0;
        if ($taxType !== 'inclusive') {
            $exclusiveTax = $detail->tax_type !== null
                ? (int) ($detail->tax_amount ?? 0)
                : $this->taxService->calculateLineItem(
                    $lineTotal,
                    'exclusive',
                    (float) ($detail->product?->tax_rate ?? 0),
                )['tax_amount'];
        }
        $taxAllocations = $this->profitCalculator->allocate($exclusiveTax, $weights);

        $lineComponents = $this->profitCalculator->lineComponents($detail);
        $inclusiveAllocations = $this->profitCalculator->allocate(
            (int) $lineComponents['inclusive_tax'],
            $weights,
        );
        $discountAllocations = $this->profitCalculator->allocate($discountAllocation, $weights);

        $modifierComponents = [];
        foreach ($modifiers as $index => $modifier) {
            $qty = max(1, (int) ($modifier->qty ?? 1));
            $modifierComponents[] = [
                'modifier' => $modifier,
                'qty' => $qty,
                'total' => $modifierTotals[$index],
                'tax_allocation' => $taxAllocations[$index + 1],
                'profit_total' => $modifierTotals[$index]
                    - $inclusiveAllocations[$index + 1]
                    - $discountAllocations[$index + 1]
                    - (int) ($modifier->cost_delta ?? 0) * $qty,
            ];
        }

        return [
            'product_total' => $productTotal,
            'product_tax_allocation' => $taxAllocations[0],
            'product_profit_total' => (int) round(
                $productTotal
                - $inclusiveAllocations[0]
                - $discountAllocations[0]
                - (float) $lineComponents['product_cost']
            ),
            'modifiers' => $modifierComponents,
        ];
    }

    /** Alokasi potongan pengurang profit per detail, proporsional total baris. */
    public function discountAllocationsByDetail(Transaction $transaction): array
    {
        $transaction->loadMissing(['details', 'adjustments']);
        $details = $transaction->details->values();
        $allocations = $this->profitCalculator->allocate(
            $this->financialFlowService->profitDiscountTotal($transaction),
            $details->map(fn (TransactionDetail $detail) => max(0, (int) $detail->price))->all(),
        );

        $byDetailId = [];
        foreach ($details as $index => $detail) {
            $byDetailId[$detail->id] = $allocations[$index];
        }

        return $byDetailId;
    }

    /**
     * Kenaikan kumulatif satu komponen: nilai komponen x qty kumulatif
     * / qty terjual, dibulatkan kumulatif agar retur bertahap
     * berjumlah tepat nilai komponen dan tidak pernah melebihinya.
     */
    private function cumulativeIncrement(int $componentTotal, float $returnedBefore, float $qtyReturn, int $qtySold): int
    {
        $qtySold = max(1, $qtySold);
        $cumulative = fn (float $returned) => (int) round(
            $componentTotal * min($returned, $qtySold) / $qtySold
        );

        return $cumulative($returnedBefore + $qtyReturn) - $cumulative($returnedBefore);
    }

    public function calculateSettlement(Transaction $transaction, int $totalReturnAmount, string $returnType): array
    {
        $resolvedReturnType = ! $transaction->customer_id && $returnType === 'store_credit'
            ? 'refund_cash'
            : $returnType;

        $refundAmount = 0;
        $creditedAmount = 0;
        $receivableTotalAfter = null;

        if ($transaction->payment_method === 'pay_later' && $transaction->receivable) {
            $currentTotal = (int) $transaction->receivable->total;
            $paid = (int) $transaction->receivable->paid;
            $receivableTotalAfter = max(0, $currentTotal - $totalReturnAmount);
            $settlementAmount = max(0, $paid - $receivableTotalAfter);

            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $settlementAmount;
            } else {
                $refundAmount = $settlementAmount;
            }
        } elseif ($transaction->payment_status === PaymentStatus::Paid) {
            if ($resolvedReturnType === 'store_credit') {
                $creditedAmount = $totalReturnAmount;
            } else {
                $refundAmount = $totalReturnAmount;
            }
        }

        return [
            'return_type' => $resolvedReturnType,
            'refund_amount' => $refundAmount,
            'credited_amount' => $creditedAmount,
            'receivable_total_after' => $receivableTotalAfter,
        ];
    }

    public function determineReceivableStatus(int $total, int $paid, $dueDate): string
    {
        if ($paid >= $total) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partial';
        }

        if ($dueDate && now()->startOfDay()->gt($dueDate->copy()->startOfDay())) {
            return 'overdue';
        }

        return 'unpaid';
    }

    public function getCompletedReturnedQtyMap(int $transactionId, ?int $excludeSalesReturnId = null): Collection
    {
        return SalesReturnItem::query()
            ->selectRaw('transaction_detail_id, COALESCE(SUM(qty_return), 0) as total_qty')
            ->whereHas('salesReturn', function (Builder $query) use ($transactionId, $excludeSalesReturnId) {
                $query->where('transaction_id', $transactionId)
                    ->where('status', 'completed');

                if ($excludeSalesReturnId) {
                    $query->where('id', '!=', $excludeSalesReturnId);
                }
            })
            ->groupBy('transaction_detail_id')
            ->pluck('total_qty', 'transaction_detail_id');
    }

    /**
     * Qty modifier yang sudah diretur selesai per
     * transaction_detail_modifier_id. Retur lama tanpa pilihan
     * modifier dihitung implisit proporsional qty produk yang
     * diretur, karena nominal lamanya mencakup porsi modifier.
     */
    public function getCompletedReturnedModifierQtyMap(int $transactionId, ?int $excludeSalesReturnId = null): Collection
    {
        $items = SalesReturnItem::query()
            ->with(['modifiers', 'transactionDetail.modifiers'])
            ->whereHas('salesReturn', function (Builder $query) use ($transactionId, $excludeSalesReturnId) {
                $query->where('transaction_id', $transactionId)
                    ->where('status', 'completed');

                if ($excludeSalesReturnId) {
                    $query->where('id', '!=', $excludeSalesReturnId);
                }
            })
            ->get();

        $map = collect();
        foreach ($items as $item) {
            if ($item->has_modifier_selection) {
                foreach ($item->modifiers as $modifier) {
                    if ($modifier->transaction_detail_modifier_id) {
                        $id = (int) $modifier->transaction_detail_modifier_id;
                        $map[$id] = (float) ($map[$id] ?? 0) + (float) $modifier->qty_return;
                    }
                }
            } elseif ($item->transactionDetail) {
                $qtySold = max(1, (int) $item->transactionDetail->qty);
                foreach ($item->transactionDetail->modifiers as $modifier) {
                    $implicit = max(1, (int) ($modifier->qty ?? 1)) * (int) $item->qty_return / $qtySold;
                    $map[$modifier->id] = (float) ($map[$modifier->id] ?? 0) + $implicit;
                }
            }
        }

        return $map;
    }

    public function generateCode(): string
    {
        do {
            $code = 'SR-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));
        } while (SalesReturn::where('code', $code)->exists());

        return $code;
    }

    public function ensureDraft(SalesReturn $salesReturn): void
    {
        if (! $salesReturn->isDraft()) {
            throw ValidationException::withMessages([
                'sales_return' => 'Retur penjualan yang sudah selesai tidak dapat diubah lagi.',
            ]);
        }
    }

    public function ensureSalesReturnTablesExist(): void
    {
        if (! Schema::hasTable('sales_returns') || ! Schema::hasTable('sales_return_items')) {
            abort(503, 'Fitur retur penjualan belum siap. Jalankan migrasi database terlebih dahulu.');
        }
    }

    public function auditPayload(SalesReturn $salesReturn): array
    {
        return [
            'code' => $salesReturn->code,
            'status' => $salesReturn->status?->value,
            'return_type' => $salesReturn->return_type?->value,
            'refund_amount' => (int) $salesReturn->refund_amount,
            'credited_amount' => (int) $salesReturn->credited_amount,
            'total_return_amount' => (int) $salesReturn->total_return_amount,
            'transaction_id' => (int) $salesReturn->transaction_id,
            'items_summary' => $salesReturn->items->map(fn (SalesReturnItem $item) => [
                'product_id' => $item->product_id,
                'product_title' => $item->product?->title,
                'qty_return' => (int) $item->qty_return,
                'subtotal_return' => (int) $item->subtotal_return,
                'restock_to_inventory' => (bool) $item->restock_to_inventory,
                'modifiers' => $item->modifiers->map(fn ($modifier) => [
                    'name' => $modifier->name,
                    'qty_return' => (float) $modifier->qty_return,
                    'subtotal' => (int) $modifier->subtotal,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
