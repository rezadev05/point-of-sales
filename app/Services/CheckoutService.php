<?php

namespace App\Services;

use App\Events\TransactionCompleted;
use App\Models\Cart;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Support\Checkout\CheckoutContext;
use App\Support\Checkout\CheckoutResult;
use App\Support\TransactionId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
        private readonly PriceListService $priceListService,
        private readonly BatchService $batchService,
        private readonly TransactionTenderService $tenderService,
        private readonly StockMutationService $stockMutationService,
        private readonly KitchenTicketService $kitchenTicketService,
        private readonly FinancialFlowService $financialFlowService,
        private readonly ProfitCalculator $profitCalculator,
        private readonly WhatsappReceiptService $whatsappReceiptService,
    ) {}

    public function execute(CheckoutContext $ctx): CheckoutResult
    {
        $result = DB::transaction(function () use ($ctx) {
            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $ctx->userId,
                lockForUpdate: true,
            );

            $carts = Cart::with(['product', 'modifiers'])
                ->where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->get();

            if ($carts->isEmpty()) {
                abort(422, 'Keranjang kosong.');
            }

            $pricingPreview = $this->pricingService->previewCart($carts, $ctx->customer, null, $ctx->outlet);
            $checkoutPreview = $this->loyaltyService->previewCheckout(
                $pricingPreview,
                $ctx->customer,
                [
                    'manual_discount' => $ctx->manualDiscount,
                    'shipping_cost' => $ctx->shippingCost,
                    'redeem_points' => $ctx->requestedRedeemPoints,
                    'voucher' => $ctx->voucher,
                    'fields' => $ctx->fields,
                ],
                null,
                $ctx->outlet,
            );

            $grandTotal = (int) data_get($checkoutPreview, 'summary.grand_total', 0);
            $appliedManualDiscount = (int) data_get($checkoutPreview, 'summary.manual_discount_total', 0);
            $loyaltyDiscount = (int) data_get($checkoutPreview, 'summary.loyalty_discount_total', 0);
            $voucherDiscount = (int) data_get($checkoutPreview, 'summary.voucher_discount_total', 0);
            $subtotalAfterPromo = (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0);

            if ($ctx->isCashPayment && $ctx->cashAmount < $grandTotal) {
                throw ValidationException::withMessages([
                    'cash' => 'Uang tunai kurang dari total belanja.',
                ]);
            }

            $tenders = $ctx->useTenders
                ? $this->tenderService->normalize($ctx->tenderInput, $grandTotal, allowEmpty: false, outlet: $ctx->outlet)
                : [];

            $tenderCash = (int) collect($tenders)->where('method', TransactionTender::METHOD_CASH)->sum('cash_received');
            $tenderChange = (int) collect($tenders)->sum('change');
            $paymentMethod = $ctx->useTenders
                ? (count($tenders) > 1 ? 'split' : $tenders[0]['method'])
                : ($ctx->isPayLater ? 'pay_later' : ($ctx->paymentGateway ?: 'cash'));
            // QRIS Dinamis manual langsung lunas kayak kode lama (tanpa callback).
            $isManualQris = $ctx->paymentGateway === PaymentSetting::GATEWAY_QRIS
                && (PaymentSetting::forOutlet($ctx->outlet)?->isGatewayReady(PaymentSetting::GATEWAY_QRIS) ?? false);
            $paymentStatus = $ctx->useTenders
                ? $this->tenderService->aggregateStatus($tenders)
                : (($ctx->isCashPayment || $isManualQris) ? 'paid' : ($ctx->isPayLater ? 'unpaid' : 'pending'));
            $tenderBankAccountId = $ctx->useTenders
                ? (collect($tenders)->firstWhere('bank_account_id', '!==', null)['bank_account_id'] ?? null)
                : ($ctx->paymentGateway === 'bank_transfer' ? $ctx->bankAccountId : null);

            $transaction = Transaction::create([
                'cashier_id' => $ctx->userId,
                'cashier_shift_id' => $activeShift->id,
                'warehouse_id' => $activeShift->warehouse_id,
                'customer_id' => $ctx->customer?->id,
                'invoice' => TransactionId::generate(),
                'cash' => $ctx->useTenders ? $tenderCash : $ctx->cashAmount,
                'change' => $ctx->useTenders ? $tenderChange : max(0, $ctx->cashAmount - $grandTotal),
                'discount' => $appliedManualDiscount,
                'loyalty_points_redeemed' => (int) data_get($checkoutPreview, 'summary.applied_redeem_points', 0),
                'loyalty_discount_total' => $loyaltyDiscount,
                'customer_voucher_discount' => $voucherDiscount,
                'customer_voucher_code' => data_get($checkoutPreview, 'voucher.code'),
                'customer_voucher_name' => data_get($checkoutPreview, 'voucher.name'),
                'shipping_cost' => $ctx->shippingCost,
                // Snapshot flag aliran keuangan ongkir saat checkout.
                'shipping_in_revenue' => $this->financialFlowService->shippingFlags()['in_revenue'],
                'shipping_in_profit' => $this->financialFlowService->shippingFlags()['in_profit'],
                'custom_reducing_total' => (int) data_get($checkoutPreview, 'summary.custom_reducing_total', 0),
                'custom_additive_total' => (int) data_get($checkoutPreview, 'summary.custom_additive_total', 0),
                'grand_total' => $grandTotal,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'bank_account_id' => $tenderBankAccountId,
                'order_type' => $ctx->orderType,
                'note' => $ctx->note,
                'tax_rate' => data_get($checkoutPreview, 'summary.tax_rate'),
                'tax_total' => data_get($checkoutPreview, 'summary.tax_total', 0),
                'tax_exclusive_total' => data_get($checkoutPreview, 'summary.tax_exclusive_total', 0),
                'tax_inclusive_total' => data_get($checkoutPreview, 'summary.tax_inclusive_total', 0),
                'customer_npwp' => $ctx->customerNpwp,
                'price_list_id' => $this->priceListService->getApplicablePriceList($ctx->customer, $ctx->outlet)?->id,
                'client_uuid' => $ctx->clientUuid,
                'sync_fingerprint' => $ctx->syncFingerprint,
            ]);

            if ($ctx->useTenders) {
                $transaction->tenders()->createMany($tenders);
            }

            $snapshots = data_get($checkoutPreview, 'custom_field_snapshots', []);
            if ($snapshots) {
                $transaction->adjustments()->createMany($snapshots);
            }

            $this->processCartItems($transaction, $carts, $pricingPreview, $activeShift->warehouse_id, $ctx->userId, $checkoutPreview);

            // Profit non-produk (ongkir/kolom penambah masuk profit)
            // sebagai satu baris penyesuaian, terpisah dari profit baris.
            $transaction->load('adjustments');
            $additiveProfit = $this->financialFlowService->additiveProfitTotal($transaction);
            if ($additiveProfit !== 0) {
                $transaction->profits()->create([
                    'transaction_id' => $transaction->id,
                    'kind' => 'adjustment',
                    'total' => $additiveProfit,
                ]);
            }

            if (in_array($ctx->orderType, ['takeaway', 'delivery'], true)) {
                $this->kitchenTicketService->createForTransaction($transaction);
            }

            Cart::where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->delete();

            $this->loyaltyService->finalizeTransaction($transaction, $ctx->customer, $checkoutPreview);

            if ($ctx->isPayLater) {
                Receivable::create([
                    'customer_id' => $ctx->customer?->id,
                    'transaction_id' => $transaction->id,
                    'invoice' => $transaction->invoice,
                    'total' => $grandTotal,
                    'paid' => 0,
                    'due_date' => $ctx->dueDate,
                    'status' => 'unpaid',
                ]);
            }

            $needsDiscountApproval = $appliedManualDiscount > 0 && $transaction->needsDiscountApproval();

            return new CheckoutResult(
                transaction: $transaction->fresh(['customer']),
                pricingPreview: $pricingPreview,
                checkoutPreview: $checkoutPreview,
                needsDiscountApproval: $needsDiscountApproval,
                appliedManualDiscount: $appliedManualDiscount,
                tenders: $tenders,
                paymentMethod: $paymentMethod,
                paymentStatus: $paymentStatus,
                tenderBankAccountId: $tenderBankAccountId,
            );
        });

        TransactionCompleted::dispatch($result->transaction, $ctx->userId);

        // Struk WhatsApp otomatis (bila toggle aktif): dijalankan setelah
        // respons, kegagalannya hanya tercatat di log pengiriman.
        $this->whatsappReceiptService->queueAutomaticIfEnabled($result->transaction);

        return $result;
    }

    private function processCartItems(
        Transaction $transaction,
        $carts,
        array $pricingPreview,
        ?int $warehouseId,
        int $userId,
        array $checkoutPreview = [],
    ): void {
        $pricingItems = collect($pricingPreview['items']);
        $itemTaxes = collect(data_get($checkoutPreview, 'item_taxes', []))
            ->filter(fn ($tax) => ($tax['cart_id'] ?? null) !== null)
            ->keyBy('cart_id');
        $transaction->loadMissing('adjustments');

        // Komponen profit semua baris dulu, agar alokasi seluruh
        // potongan (manual + voucher + loyalitas + kolom pengurang
        // masuk profit) proporsional dan berjumlah tepat.
        $lineComponents = [];
        foreach ($carts as $cart) {
            $pricingItem = $pricingItems->firstWhere('cart_id', $cart->id);
            $product = Product::find($cart->product_id);
            $unitCost = $product->is_composite
                ? $product->components->sum(fn ($component) => $component->buy_price * (float) $component->pivot->qty)
                : $product->buy_price * (float) ($cart->conversion_factor ?? 1);
            // Modal modifier total per baris, tidak dikali qty produk.
            $modifierCost = $cart->modifiers->sum(
                fn ($modifier) => (int) ($modifier->cost_delta ?? 0) * max(1, (int) ($modifier->qty ?? 1))
            );
            $itemTax = $itemTaxes->get($cart->id, []);
            $lineComponents[$cart->id] = [
                'line_total' => (int) data_get($pricingItem, 'line_total', $cart->price),
                'product_cost' => $unitCost * $cart->qty,
                'modifier_cost' => $modifierCost,
                'inclusive_tax' => ($itemTax['tax_type'] ?? null) === 'inclusive'
                    ? (int) ($itemTax['tax_amount'] ?? 0)
                    : 0,
                'unit_cost' => (int) round($unitCost),
                'tax_type' => $itemTax['tax_type'] ?? ($product->tax_type ?? 'exclusive'),
                'tax_rate' => $itemTax['tax_rate'] ?? (float) ($product->tax_rate ?? 0),
                'tax_amount' => (int) ($itemTax['tax_amount'] ?? 0),
            ];
        }
        $lineProfits = $this->profitCalculator->lineProfits(
            array_values($lineComponents),
            $this->financialFlowService->profitDiscountTotal($transaction)
        );
        $lineProfitsByCartId = array_combine(array_keys($lineComponents), $lineProfits);

        foreach ($carts as $cart) {
            $pricingItem = $pricingItems->firstWhere('cart_id', $cart->id);
            $lineTotal = (int) data_get($pricingItem, 'line_total', $cart->price);
            $linePromoDiscount = (int) data_get($pricingItem, 'line_discount_total', 0);
            $baseUnitPrice = (int) data_get($pricingItem, 'base_unit_price', $cart->product->sell_price);
            $unitPrice = (int) data_get($pricingItem, 'effective_unit_price', $cart->product->sell_price);

            $detail = $transaction->details()->create([
                'transaction_id' => $transaction->id,
                'product_id' => $cart->product_id,
                'unit_id' => $cart->unit_id,
                'conversion_factor' => $cart->conversion_factor,
                'qty' => $cart->qty,
                'note' => $cart->note,
                'base_unit_price' => $baseUnitPrice,
                'unit_price' => $unitPrice,
                'price' => $lineTotal,
                'discount_total' => $linePromoDiscount,
                'pricing_rule_id' => data_get($pricingItem, 'pricing_rule.id'),
                'pricing_rule_name' => data_get($pricingItem, 'pricing_rule.name'),
                'pricing_rule_kind' => data_get($pricingItem, 'pricing_rule.kind'),
                'pricing_group_key' => data_get($pricingItem, 'pricing_group_key'),
                'pricing_group_label' => data_get($pricingItem, 'pricing_group_label'),
                'unit_cost' => $lineComponents[$cart->id]['unit_cost'],
                'tax_type' => $lineComponents[$cart->id]['tax_type'],
                'tax_rate' => $lineComponents[$cart->id]['tax_rate'],
                'tax_amount' => $lineComponents[$cart->id]['tax_amount'],
            ]);

            $detail->modifiers()->createMany(
                $cart->modifiers->map(fn ($modifier) => [
                    'modifier_id' => $modifier->modifier_id,
                    'modifier_group_id' => $modifier->modifier_group_id,
                    'group_name' => $modifier->group_name,
                    'name' => $modifier->name,
                    'price_delta' => $modifier->price_delta,
                    'cost_delta' => (int) ($modifier->cost_delta ?? 0),
                    'qty' => max(1, (int) ($modifier->qty ?? 1)),
                ])->all()
            );

            $product = Product::find($cart->product_id);

            $transaction->profits()->create([
                'transaction_id' => $transaction->id,
                'transaction_detail_id' => $detail->id,
                'kind' => 'line',
                'total' => $lineProfitsByCartId[$cart->id],
            ]);

            if ($product->is_composite) {
                $product->load('components');
                foreach ($product->components as $component) {
                    if (! $component->tracksStock()) {
                        continue;
                    }

                    $componentQty = (int) round((float) $component->pivot->qty * $cart->qty);
                    $pw = $warehouseId
                        ? ProductWarehouse::where([
                            'product_id' => $component->id,
                            'warehouse_id' => $warehouseId,
                        ])->lockForUpdate()->first()
                        : null;
                    $available = $pw ? (int) $pw->stock : (int) $component->stock;
                    if ($available < $componentQty) {
                        throw ValidationException::withMessages([
                            'stock' => "Stok komponen {$component->title} tidak mencukupi. Tersedia: {$available}.",
                        ]);
                    }
                    $stockBefore = $available;
                    if ($pw) {
                        $pw->decrement('stock', $componentQty);
                    }
                    $component->decrement('stock', $componentQty);

                    $this->stockMutationService->recordMutation(
                        product: $component,
                        warehouseId: $warehouseId,
                        referenceType: 'transaction',
                        referenceId: $transaction->id,
                        mutationType: 'out',
                        qty: $componentQty,
                        stockBefore: $stockBefore,
                        stockAfter: $stockBefore - $componentQty,
                        notes: "Penjualan {$transaction->invoice} (komponen komposit {$product->title})",
                        userId: $userId,
                    );
                }
            } elseif ($product->tracksStock()) {
                $baseQty = (int) round($cart->qty * (float) ($cart->conversion_factor ?? 1));

                $pw = $warehouseId
                    ? ProductWarehouse::where([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                    ])->lockForUpdate()->first()
                    : null;
                $available = $pw ? (int) $pw->stock : (int) $product->stock;
                if ($available < $baseQty) {
                    throw ValidationException::withMessages([
                        'stock' => "Stok {$product->title} tidak mencukupi. Tersedia: {$available}.",
                    ]);
                }
                $stockBefore = $available;
                if ($pw) {
                    $pw->decrement('stock', $baseQty);
                }
                $product->decrement('stock', $baseQty);

                $this->stockMutationService->recordMutation(
                    product: $product,
                    warehouseId: $warehouseId,
                    referenceType: 'transaction',
                    referenceId: $transaction->id,
                    mutationType: 'out',
                    qty: $baseQty,
                    stockBefore: $stockBefore,
                    stockAfter: $stockBefore - $baseQty,
                    notes: "Penjualan {$transaction->invoice}",
                    userId: $userId,
                );

                if ($warehouseId) {
                    $batches = ProductBatch::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouseId)
                        ->where('stock', '>', 0)
                        ->where(function (Builder $q) {
                            $q->whereNull('expired_at')->orWhere('expired_at', '>', now());
                        })
                        ->orderBy('expired_at')
                        ->orderBy('received_at')
                        ->lockForUpdate()
                        ->get();

                    if ($batches->isNotEmpty()) {
                        $covered = (int) $batches->sum('stock');
                        if ($covered < $baseQty) {
                            throw ValidationException::withMessages([
                                'stock' => "Stok batch {$product->title} tidak mencukupi. Tersedia: {$covered}.",
                            ]);
                        }
                        $remaining = $baseQty;
                        $firstBatchId = null;
                        foreach ($batches as $batch) {
                            if ($remaining <= 0) {
                                break;
                            }
                            $take = min((int) $batch->stock, $remaining);
                            $batch->decrement('stock', $take);
                            $remaining -= $take;
                            $firstBatchId ??= $batch->id;
                            $detail->batchAllocations()->create([
                                'product_batch_id' => $batch->id,
                                'qty' => $take,
                            ]);
                        }
                        $detail->update(['product_batch_id' => $firstBatchId]);
                    }
                }
            }
        }
    }
}
