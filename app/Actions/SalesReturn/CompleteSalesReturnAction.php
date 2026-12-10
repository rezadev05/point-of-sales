<?php

namespace App\Actions\SalesReturn;

use App\Enums\SalesReturnType;
use App\Models\CustomerCredit;
use App\Models\ProductWarehouse;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\CashierShiftService;
use App\Services\FinancialFlowService;
use App\Services\ProfitCalculator;
use App\Services\SalesReturnService;
use App\Services\StockMutationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteSalesReturnAction
{
    public function __construct(
        private readonly SalesReturnService $salesReturnService,
        private readonly CashierShiftService $cashierShiftService,
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
        private readonly FinancialFlowService $financialFlowService,
        private readonly ProfitCalculator $profitCalculator,
    ) {}

    public function execute(SalesReturn $salesReturn, User $actor): SalesReturn
    {
        $this->salesReturnService->ensureDraft($salesReturn);
        $before = $this->salesReturnService->auditPayload($salesReturn);

        DB::transaction(function () use ($salesReturn, $actor) {
            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $actor->id,
                lockForUpdate: true
            );

            $salesReturn->load([
                'transaction.receivable',
                'transaction.adjustments',
                'transaction.details.modifiers',
                'transaction.details.product',
                'items.product',
                'items.modifiers',
                'items.transactionDetail.modifiers',
            ]);

            // Profit baris transaksi asal (termasuk alokasi potongan
            // dan modal modifier) untuk dibalik proporsional.
            $lineProfits = $this->profitCalculator->transactionLineProfits(
                $salesReturn->transaction,
                $this->financialFlowService
            );

            if ($salesReturn->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'sales_return' => 'Draft retur belum memiliki item.',
                ]);
            }

            $returnedQtyMap = $this->salesReturnService->getCompletedReturnedQtyMap(
                $salesReturn->transaction_id,
                excludeSalesReturnId: $salesReturn->id,
            );

            $returnedModifierQtyMap = $this->salesReturnService->getCompletedReturnedModifierQtyMap(
                $salesReturn->transaction_id,
                excludeSalesReturnId: $salesReturn->id,
            );

            foreach ($salesReturn->items as $item) {
                $detail = $item->transactionDetail;

                if (! $detail || ($item->qty_return < 1 && $item->modifiers->sum('qty_return') < 1)) {
                    throw ValidationException::withMessages([
                        'sales_return' => 'Seluruh item retur harus memiliki kuantitas produk atau modifier minimal 1.',
                    ]);
                }

                $returnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                $remainingQty = (int) $detail->qty - $returnedBefore;

                if ($item->qty_return > $remainingQty) {
                    throw ValidationException::withMessages([
                        'sales_return' => 'Ada item retur yang melebihi sisa qty yang bisa diretur.',
                    ]);
                }

                foreach ($item->modifiers as $modifier) {
                    $modifierReturnedBefore = (float) ($returnedModifierQtyMap[$modifier->transaction_detail_modifier_id] ?? 0);
                    if ((float) $modifier->qty_return > $modifier->qty_sold - $modifierReturnedBefore + 0.0001) {
                        throw ValidationException::withMessages([
                            'sales_return' => "Qty retur modifier {$modifier->name} melebihi sisa yang bisa diretur.",
                        ]);
                    }
                }
            }

            foreach ($salesReturn->items as $item) {
                $detail = $item->transactionDetail;

                // Stock effect is in base units: selling qty x conversion factor.
                $baseQty = (int) round((int) $item->qty_return * (float) ($detail->conversion_factor ?? 1));

                if ($item->qty_return > 0 && $item->restock_to_inventory && $item->product) {
                    $product = $item->product()->lockForUpdate()->first();

                    if ($product) {
                        $stockBefore = (int) $product->stock;
                        $stockAfter = $stockBefore + $baseQty;

                        $product->update([
                            'stock' => $stockAfter,
                        ]);

                        // Restock to transaction warehouse
                        $transactionWarehouseId = $salesReturn->transaction->warehouse_id;
                        if ($transactionWarehouseId) {
                            ProductWarehouse::where([
                                'product_id' => $product->id,
                                'warehouse_id' => $transactionWarehouseId,
                            ])->increment('stock', $baseQty);
                        }

                        $this->stockMutationService->recordSalesReturnRestock(
                            product: $product,
                            salesReturn: $salesReturn,
                            stockBefore: $stockBefore,
                            stockAfter: $stockAfter,
                            reason: $item->return_reason,
                            userId: $actor->id,
                        );
                    }
                }

                $returnedBefore = (int) ($returnedQtyMap[$detail->id] ?? 0);
                // Retur baru membalik profit komponen produk + modifier
                // yang dipilih (tersimpan saat draft dibuat); retur lama
                // tanpa pilihan modifier tetap proporsional qty produk.
                $margin = $item->has_modifier_selection
                    ? (int) ($item->profit_reversal ?? 0)
                    : $this->profitCalculator->returnReversal(
                        $lineProfits[$detail->id] ?? 0,
                        (int) $detail->qty,
                        $returnedBefore,
                        (int) $item->qty_return
                    );
                if (! $item->has_modifier_selection) {
                    $item->update(['profit_reversal' => $margin]);
                }

                Profit::create([
                    'transaction_id' => $salesReturn->transaction_id,
                    'transaction_detail_id' => $detail->id,
                    'kind' => 'return',
                    'total' => -$margin,
                ]);
            }

            $salesReturn->loadMissing('transaction.receivable');
            $settlement = $this->salesReturnService->calculateSettlement(
                $salesReturn->transaction,
                (int) $salesReturn->total_return_amount,
                $salesReturn->return_type->value
            );

            $salesReturn->update([
                'cashier_shift_id' => $activeShift->id,
                'warehouse_id' => $salesReturn->transaction->warehouse_id,
                'return_type' => $settlement['return_type'],
                'refund_amount' => $settlement['refund_amount'],
                'credited_amount' => $settlement['credited_amount'],
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            if ($salesReturn->transaction->payment_method === 'pay_later' && $salesReturn->transaction->receivable) {
                $receivable = $salesReturn->transaction->receivable()->lockForUpdate()->first();

                if ($receivable) {
                    $receivable->update([
                        'total' => $settlement['receivable_total_after'],
                        'status' => $this->salesReturnService->determineReceivableStatus(
                            total: $settlement['receivable_total_after'],
                            paid: (int) $receivable->paid,
                            dueDate: $receivable->due_date,
                        ),
                    ]);
                }
            }

            if (
                $salesReturn->return_type === SalesReturnType::StoreCredit
                && $salesReturn->customer_id
                && $salesReturn->credited_amount > 0
            ) {
                CustomerCredit::create([
                    'customer_id' => $salesReturn->customer_id,
                    'sales_return_id' => $salesReturn->id,
                    'amount' => $salesReturn->credited_amount,
                    'balance' => $salesReturn->credited_amount,
                    'notes' => 'Saldo toko dari retur penjualan '.$salesReturn->code,
                ]);
            }
        });

        $salesReturn->refresh();
        $salesReturn->load('items.product', 'items.modifiers');
        $this->auditLogService->log(
            event: 'sales_return.completed',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Retur penjualan diselesaikan.',
            before: $before,
            after: $this->salesReturnService->auditPayload($salesReturn),
        );

        return $salesReturn;
    }
}
