<?php

namespace App\Services;

use App\Enums\DineBillStatus;
use App\Exceptions\PaymentGatewayException;
use App\Models\DineBill;
use App\Models\DineOrderItem;
use App\Models\DiscountApprovalLog;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\Dine\DineSettlementContext;
use App\Support\Dine\DineSettlementResult;
use App\Support\TransactionId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DineBillSettlementService
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly TaxService $taxService,
        private readonly LoyaltyService $loyaltyService,
        private readonly TransactionTenderService $tenderService,
        private readonly PaymentGatewayManager $paymentGatewayManager,
        private readonly DineBillService $billService,
        private readonly DineSessionService $sessionService,
        private readonly FinancialFlowService $financialFlowService,
        private readonly ProfitCalculator $profitCalculator,
        private readonly WhatsappReceiptService $whatsappReceiptService,
    ) {}

    public function settleCash(
        DineBill $bill,
        int $userId,
        int $cashAmount,
        ?string $note = null
    ): DineSettlementResult {
        return $this->settle($bill, new DineSettlementContext(
            userId: $userId,
            isCashPayment: true,
            cashAmount: $cashAmount,
            note: $note,
        ));
    }

    public function settle(DineBill $bill, DineSettlementContext $context): DineSettlementResult
    {
        $result = DB::transaction(function () use ($bill, $context) {
            $shift = $this->cashierShiftService->requireActiveShiftForUser(
                $context->userId,
                lockForUpdate: true,
            );
            $shift->loadMissing('warehouse.outlet');
            $outlet = $shift->warehouse?->outlet;

            $bill = DineBill::query()
                ->with(['session.table.area'])
                ->lockForUpdate()
                ->findOrFail($bill->id);

            if ($bill->status !== DineBillStatus::Open) {
                throw ValidationException::withMessages([
                    'bill' => 'Bill tidak dapat dibayar pada status '.$bill->status->value.'.',
                ]);
            }

            $this->sessionService->assertOutletAccess($bill->session->table, $outlet);

            $items = $bill->items()
                ->with(['product', 'modifiers'])
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'bill' => 'Bill tidak memiliki item aktif.',
                ]);
            }

            $subtotal = (int) $items->sum(fn (DineOrderItem $item) => $item->lineTotal());
            $preview = $this->discountPreview($items, $subtotal, $context, $outlet);
            $discountTotal = (int) data_get($preview, 'summary.voucher_discount_total', 0)
                + (int) data_get($preview, 'summary.loyalty_discount_total', 0)
                + (int) data_get($preview, 'summary.manual_discount_total', 0);
            $customReducingTotal = (int) data_get($preview, 'summary.custom_reducing_total', 0);
            $customAdditiveTotal = (int) data_get($preview, 'summary.custom_additive_total', 0);
            $tax = $this->calculateTax($items);
            $grandTotal = max(0, $subtotal - $discountTotal - $customReducingTotal)
                + $tax['exclusive_total'] + $customAdditiveTotal;

            $tenders = $context->useTenders
                ? $this->tenderService->normalize($context->tenderInput, $grandTotal, allowEmpty: false, outlet: $outlet)
                : [];

            $tenderCash = (int) collect($tenders)->where('method', TransactionTender::METHOD_CASH)->sum('cash_received');
            $tenderChange = (int) collect($tenders)->sum('change');
            $paymentMethod = $context->useTenders
                ? (count($tenders) > 1 ? 'split' : $tenders[0]['method'])
                : ($context->isPayLater ? 'pay_later' : ($context->paymentGateway ?: 'cash'));
            $paymentStatus = $context->useTenders
                ? $this->tenderService->aggregateStatus($tenders)
                : ($context->isCashPayment ? 'paid' : ($context->isPayLater ? 'unpaid' : 'pending'));
            $tenderBankAccountId = $context->useTenders
                ? (collect($tenders)->firstWhere('bank_account_id', '!==', null)['bank_account_id'] ?? null)
                : ($context->paymentGateway === 'bank_transfer' ? $context->bankAccountId : null);

            if ($context->isCashPayment && $context->cashAmount < $grandTotal) {
                throw ValidationException::withMessages([
                    'cash' => 'Uang tunai kurang dari total belanja.',
                ]);
            }

            $transaction = Transaction::create([
                'cashier_id' => $context->userId,
                'cashier_shift_id' => $shift->id,
                'warehouse_id' => $shift->warehouse_id,
                'customer_id' => $context->customer?->id,
                'invoice' => TransactionId::generate(),
                'cash' => $context->useTenders ? $tenderCash : ($context->isCashPayment ? $context->cashAmount : 0),
                'change' => $context->useTenders ? $tenderChange : max(0, $context->cashAmount - $grandTotal),
                'discount' => (int) data_get($preview, 'summary.manual_discount_total', 0),
                'loyalty_points_redeemed' => (int) data_get($preview, 'summary.applied_redeem_points', 0),
                'loyalty_discount_total' => (int) data_get($preview, 'summary.loyalty_discount_total', 0),
                'customer_voucher_discount' => (int) data_get($preview, 'summary.voucher_discount_total', 0),
                'customer_voucher_code' => data_get($preview, 'voucher.code'),
                'customer_voucher_name' => data_get($preview, 'voucher.name'),
                'custom_reducing_total' => $customReducingTotal,
                'custom_additive_total' => $customAdditiveTotal,
                'shipping_cost' => 0,
                'shipping_in_revenue' => $this->financialFlowService->shippingFlags()['in_revenue'],
                'shipping_in_profit' => $this->financialFlowService->shippingFlags()['in_profit'],
                'grand_total' => $grandTotal,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'bank_account_id' => $tenderBankAccountId,
                'order_type' => 'in_store',
                'note' => $context->note,
                'tax_rate' => $tax['rate'],
                'tax_total' => $tax['total'],
                'tax_exclusive_total' => $tax['exclusive_total'],
                'tax_inclusive_total' => $tax['inclusive_total'],
            ]);

            if ($context->useTenders) {
                $transaction->tenders()->createMany($tenders);
            }

            $snapshots = data_get($preview, 'custom_field_snapshots', []);
            if ($snapshots) {
                $transaction->adjustments()->createMany($snapshots);
            }

            $this->createDetails($transaction, $items);

            $transaction->load('adjustments');
            $additiveProfit = $this->financialFlowService->additiveProfitTotal($transaction);
            if ($additiveProfit !== 0) {
                $transaction->profits()->create([
                    'transaction_id' => $transaction->id,
                    'kind' => 'adjustment',
                    'total' => $additiveProfit,
                ]);
            }

            if ($context->isPayLater) {
                Receivable::create([
                    'customer_id' => $context->customer?->id,
                    'transaction_id' => $transaction->id,
                    'invoice' => $transaction->invoice,
                    'total' => $grandTotal,
                    'paid' => 0,
                    'due_date' => $context->dueDate,
                    'status' => 'unpaid',
                ]);
            }

            $this->loyaltyService->finalizeTransaction($transaction, $context->customer, $preview);

            $needsApproval = $transaction->discount > 0 && $transaction->needsDiscountApproval();

            if ($needsApproval) {
                $transaction->update([
                    'discount_approval_status' => 'pending',
                    'payment_status' => 'pending_approval',
                ]);

                DiscountApprovalLog::create([
                    'transaction_id' => $transaction->id,
                    'cashier_id' => $context->userId,
                    'requested_discount' => (int) $transaction->discount,
                    'status' => 'pending',
                ]);
            }

            if (! $needsApproval) {
                $this->createGatewayPayments(
                    $transaction,
                    $context,
                    PaymentSetting::forOutlet($outlet),
                    $tenders,
                );
            }

            $bill->update([
                'status' => $needsApproval ? DineBill::STATUS_PENDING_APPROVAL : DineBill::STATUS_SETTLED,
                'settled_at' => $needsApproval ? null : now(),
                'transaction_id' => $transaction->id,
                'customer_id' => $context->customer?->id,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal + $customReducingTotal,
                'tax_total' => $tax['total'],
                'tax_exclusive_total' => $tax['exclusive_total'],
                'tax_inclusive_total' => $tax['inclusive_total'],
                'grand_total' => $grandTotal,
            ]);

            if (! $needsApproval) {
                $this->billService->completeOrdersForBill($bill);
                $this->sessionService->closeIfIdle($bill->session);
            }

            return new DineSettlementResult(
                transaction: $transaction->fresh(['customer', 'tenders']),
                bill: $bill->fresh(),
                subtotal: $subtotal,
                discountTotal: $discountTotal,
                taxTotal: $tax['total'],
                grandTotal: $grandTotal,
                needsDiscountApproval: $needsApproval,
            );
        });

        // Struk WhatsApp otomatis (bila toggle aktif): dijalankan setelah
        // respons, kegagalannya hanya tercatat di log pengiriman.
        $this->whatsappReceiptService->queueAutomaticIfEnabled($result->transaction);

        return $result;
    }

    private function discountPreview(
        $items,
        int $subtotal,
        DineSettlementContext $context,
        ?Outlet $outlet
    ): array {
        if (
            ! $context->customer
            && ! $context->voucher
            && $context->manualDiscount === 0
            && $context->requestedRedeemPoints === 0
            && empty($context->fields)
        ) {
            return [
                'summary' => [
                    'voucher_discount_total' => 0,
                    'loyalty_discount_total' => 0,
                    'manual_discount_total' => 0,
                    'custom_reducing_total' => 0,
                    'custom_additive_total' => 0,
                    'applied_redeem_points' => 0,
                ],
                'voucher' => null,
                'custom_field_snapshots' => [],
            ];
        }

        $pricingPreview = [
            'items' => $items->map(fn (DineOrderItem $item) => [
                'product_id' => $item->product_id,
                'qty' => (int) $item->qty,
                'base_unit_price' => (int) $item->price,
                'effective_unit_price' => (int) $item->price,
                'line_total' => $item->lineTotal(),
            ])->all(),
            'summary' => [
                'base_subtotal' => $subtotal,
                'promo_discount_total' => 0,
                'subtotal_after_promo' => $subtotal,
            ],
        ];

        return $this->loyaltyService->previewCheckout(
            $pricingPreview,
            $context->customer,
            [
                'manual_discount' => $context->manualDiscount,
                'shipping_cost' => 0,
                'redeem_points' => $context->requestedRedeemPoints,
                'voucher' => $context->voucher,
                'fields' => $context->fields,
            ],
            null,
            $outlet,
        );
    }

    private function calculateTax($items): array
    {
        $total = 0;
        $exclusiveTotal = 0;
        $inclusiveTotal = 0;
        $rate = 0.0;

        foreach ($items as $item) {
            $lineTotal = $item->lineTotal();
            $type = $item->tax_type ?? 'exclusive';
            $itemRate = (float) ($item->tax_rate ?? 0);
            $result = $this->taxService->calculateLineItem($lineTotal, $type, $itemRate);

            $total += $result['tax_amount'];

            if ($type === 'inclusive') {
                $inclusiveTotal += $result['tax_amount'];
            } else {
                $exclusiveTotal += $result['tax_amount'];
            }

            if ($itemRate > 0) {
                $rate = $itemRate;
            }
        }

        return [
            'total' => $total,
            'exclusive_total' => $exclusiveTotal,
            'inclusive_total' => $inclusiveTotal,
            'rate' => $rate > 0 ? $rate : null,
        ];
    }

    private function createDetails(Transaction $transaction, $items): void
    {
        $transaction->loadMissing('adjustments');

        // Rumus profit sama persis dengan checkout POS: alokasi
        // seluruh potongan + modal produk + modal modifier.
        $lineComponents = $items->map(fn (DineOrderItem $item) => [
            'line_total' => $item->lineTotal(),
            'product_cost' => (int) $item->unit_cost * (int) $item->qty,
            // Modal modifier total per baris, tidak dikali qty produk.
            'modifier_cost' => $item->modifiers->sum(
                fn ($modifier) => (int) ($modifier->cost_delta ?? 0) * max(1, (int) ($modifier->qty ?? 1))
            ),
            // Profit inclusive dari nilai bersih tanpa PPN.
            'inclusive_tax' => $this->taxService->inclusiveTaxAmount(
                $item->lineTotal(),
                $item->tax_type ?? 'exclusive',
                (float) ($item->tax_rate ?? 0)
            ),
        ])->values()->all();
        $lineProfits = $this->profitCalculator->lineProfits(
            $lineComponents,
            $this->financialFlowService->profitDiscountTotal($transaction)
        );

        foreach ($items->values() as $index => $item) {
            $lineTotal = $item->lineTotal();

            $detail = $transaction->details()->create([
                'transaction_id' => $transaction->id,
                'product_id' => $item->product_id,
                'unit_id' => $item->unit_id,
                'conversion_factor' => $item->conversion_factor ?? 1,
                'qty' => (int) $item->qty,
                'base_unit_price' => (int) $item->price,
                'unit_price' => (int) $item->price,
                'price' => $lineTotal,
                'discount_total' => 0,
                'note' => $item->note,
                'unit_cost' => (int) $item->unit_cost,
                'tax_type' => $item->tax_type ?? 'exclusive',
                'tax_rate' => (float) ($item->tax_rate ?? 0),
                'tax_amount' => $this->taxService->calculateLineItem(
                    $lineTotal,
                    $item->tax_type ?? 'exclusive',
                    (float) ($item->tax_rate ?? 0)
                )['tax_amount'],
            ]);

            $detail->modifiers()->createMany(
                $item->modifiers->map(fn ($modifier) => [
                    'modifier_id' => $modifier->modifier_id,
                    'modifier_group_id' => $modifier->modifier_group_id,
                    'group_name' => $modifier->group_name,
                    'name' => $modifier->name,
                    'price_delta' => $modifier->price_delta,
                    'cost_delta' => (int) ($modifier->cost_delta ?? 0),
                    'qty' => max(1, (int) ($modifier->qty ?? 1)),
                ])->all()
            );

            $transaction->profits()->create([
                'transaction_id' => $transaction->id,
                'transaction_detail_id' => $detail->id,
                'kind' => 'line',
                'total' => $lineProfits[$index],
            ]);
        }
    }

    private function createGatewayPayments(
        Transaction $transaction,
        DineSettlementContext $context,
        ?PaymentSetting $setting,
        array $tenders
    ): void {
        if ($context->isPayLater) {
            return;
        }

        try {
            if ($context->useTenders) {
                $gatewayTenders = $transaction->tenders()
                    ->whereIn('method', [
                        TransactionTender::METHOD_MIDTRANS,
                        TransactionTender::METHOD_XENDIT,
                        TransactionTender::METHOD_QRIS,
                    ])
                    ->where(fn ($q) => $q->where('payment_status', TransactionTender::STATUS_PENDING)
                        ->orWhere(fn ($q2) => $q2->where('method', TransactionTender::METHOD_QRIS)->whereNull('qr_string')))
                    ->get();

                foreach ($gatewayTenders as $tender) {
                    $response = $this->paymentGatewayManager->createTenderPayment(
                        $transaction,
                        $tender,
                        $setting ?? PaymentSetting::forOutlet(null),
                    );

                    $tender->update([
                        'payment_reference' => $response['reference'] ?? null,
                        'payment_url' => $response['payment_url'] ?? null,
                        'qr_string' => $response['qr_string'] ?? null,
                    ]);
                }

                if ($gatewayTenders->count() === 1) {
                    $transaction->update(
                        $gatewayTenders->first()->only(['payment_reference', 'payment_url', 'qr_string'])
                    );
                }

                return;
            }

            if (! $context->paymentGateway) {
                return;
            }

            if (! $setting) {
                throw ValidationException::withMessages([
                    'payment_gateway' => 'Gateway pembayaran belum dikonfigurasi.',
                ]);
            }

            $ready = $context->paymentGateway === 'qris'
                ? $setting->isGatewayReady(PaymentSetting::GATEWAY_QRIS)
                    || $setting->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS)
                    || $setting->isGatewayReady(PaymentSetting::GATEWAY_XENDIT)
                : $setting->isGatewayReady($context->paymentGateway);

            if (! $ready) {
                throw ValidationException::withMessages([
                    'payment_gateway' => 'Gateway pembayaran belum dikonfigurasi.',
                ]);
            }

            $response = $context->paymentGateway === 'qris'
                ? $this->paymentGatewayManager->createQrisPayment($transaction, $setting)
                : $this->paymentGatewayManager->createPayment($transaction, $context->paymentGateway, $setting);

            $transaction->update([
                'payment_reference' => $response['reference'] ?? null,
                'payment_url' => $response['payment_url'] ?? null,
                'qr_string' => $response['qr_string'] ?? null,
            ]);
        } catch (PaymentGatewayException $exception) {
            throw ValidationException::withMessages([
                'payment_gateway' => $exception->getMessage(),
            ]);
        }
    }
}
