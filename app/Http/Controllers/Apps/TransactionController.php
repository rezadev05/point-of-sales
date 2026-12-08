<?php

namespace App\Http\Controllers\Apps;

use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exports\TransactionHistoryExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Transaction\AddToCartRequest;
use App\Http\Requests\Transaction\HoldCartRequest;
use App\Http\Requests\Transaction\PreviewPricingRequest;
use App\Http\Requests\Transaction\UpdateCartRequest;
use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DiscountApprovalLog;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\WhatsappReceiptLog;
use App\Queries\Transactions\TransactionIndexQuery;
use App\Services\AuditLogService;
use App\Services\BatchService;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\LoyaltyService;
use App\Services\ModifierService;
use App\Services\OutletAccessService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\PriceListService;
use App\Services\PricingService;
use App\Services\ReceiptDisplayService;
use App\Services\TransactionTenderService;
use App\Services\UnitConversionService;
use App\Services\WhatsappReceiptService;
use App\Support\CartLineSignature;
use App\Support\Checkout\CheckoutContext;
use App\Support\CurrentPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class TransactionController extends Controller
{
    public function __construct(
        protected readonly CashierShiftService $cashierShiftService,
        protected readonly AuditLogService $auditLogService,
        protected readonly PricingService $pricingService,
        protected readonly LoyaltyService $loyaltyService,
        protected readonly PriceListService $priceListService,
        protected readonly BatchService $batchService,
        protected readonly TransactionTenderService $tenderService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly CheckoutService $checkoutService,
        protected readonly ModifierService $modifierService,
        protected readonly TransactionIndexQuery $transactionIndexQuery,
    ) {}

    /**
     * index
     *
     * @return void
     */
    public function index()
    {
        return Inertia::render(
            'Dashboard/Transactions/Index',
            $this->transactionIndexQuery->posScreenData(auth()->user())
        );
    }

    /**
     * searchProduct
     *
     * @param  mixed  $request
     * @return void
     */
    public function searchProduct(Request $request)
    {
        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $product = Product::where('barcode', $request->barcode)
            ->whereHas('warehouses', fn ($q) => $q->where('product_warehouse.warehouse_id', $warehouseId))
            ->first();

        if ($product) {
            $pivotStock = $product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0;

            return response()->json([
                'success' => true,
                'data' => [
                    ...$product->toArray(),
                    'stock' => $pivotStock,
                ],
            ]);
        }

        return response()->json([
            'success' => false,
            'data' => null,
        ]);
    }

    public function previewPricing(PreviewPricingRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $customer = isset($validated['customer_id'])
            ? Customer::find($validated['customer_id'])
            : null;
        $voucher = isset($validated['customer_voucher_id'])
            ? CustomerVoucher::find($validated['customer_voucher_id'])
            : null;
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->loadMissing('warehouse.outlet');

        $carts = Cart::with('product.category')
            ->where('cashier_id', $request->user()->id)
            ->active()
            ->latest()
            ->get();

        $pricingPreview = $this->pricingService->previewCart($carts, $customer, null, $activeShift?->warehouse?->outlet);

        return response()->json([
            'success' => true,
            'data' => $this->loyaltyService->previewCheckout($pricingPreview, $customer, [
                'manual_discount' => (int) ($validated['discount'] ?? 0),
                'shipping_cost' => (int) ($validated['shipping_cost'] ?? 0),
                'redeem_points' => (int) ($validated['redeem_points'] ?? 0),
                'voucher' => $voucher,
                'fields' => $validated['fields'] ?? null,
            ], null, $activeShift?->warehouse?->outlet),
        ]);
    }

    /**
     * addToCart
     *
     * @param  mixed  $request
     * @return void
     */
    public function addToCart(AddToCartRequest $request)
    {
        $validated = $request->validated();

        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $product = Product::whereId($validated['product_id'])->first();

        if (! $product) {
            return redirect()->back()->withErrors(['message' => 'Product not found.'])->with('error', 'Product not found.');
        }

        [$modifierIds, $modifierQuantities] = $this->modifierService->normalizeSelectionInput($validated);
        $snapshot = $this->modifierService->selectionSnapshot($product, $modifierIds, $modifierQuantities);
        $modifierDelta = $this->modifierService->deltaFor($snapshot);
        $note = $validated['note'] ?? null;
        $lineSignature = CartLineSignature::make(array_column($snapshot, 'modifier_id'), $note, $modifierQuantities);

        // ponytail: composite branch skips unit logic; null unit_id is fine for composite carts
        $unitId = null;

        // Composite: check component stock (termasuk qty yang sudah di keranjang)
        if ($product->is_composite) {
            $product->load('components');
            $existingQty = (int) Cart::where('product_id', $product->id)
                ->where('cashier_id', auth()->user()->id)
                ->where('unit_id', $unitId)
                ->where('line_signature', $lineSignature)
                ->active()
                ->value('qty');
            foreach ($product->components as $component) {
                if (! $component->tracksStock()) {
                    continue;
                }

                $needed = (float) $component->pivot->qty * ($existingQty + $validated['qty']);
                $whProduct = $component->warehouses()->where('warehouse_id', $warehouseId)->first();
                $avail = $whProduct?->pivot->stock ?? 0;
                if ($avail < $needed) {
                    return redirect()->back()->withErrors(['message' => "Stok {$component->title} tidak mencukupi."])->with('error', "Stok {$component->title} tidak mencukupi.");
                }
            }
            // Composite price = sum component prices
            $sellPrice = $product->compositeSellPrice();
        } else {
            $unitId = isset($validated['unit_id']) ? (int) $validated['unit_id'] : $product->baseUnit()?->id;

            // Reject an explicitly provided unit that does not belong to this product
            if (! empty($validated['unit_id'] ?? null) && ! $product->units()->whereKey($unitId)->exists()) {
                return redirect()->back()->withErrors(['message' => 'Satuan tidak valid untuk produk ini.'])->with('error', 'Satuan tidak valid untuk produk ini.');
            }

            $unitConversion = app(UnitConversionService::class);

            if ($product->tracksStock()) {
                $baseQty = $unitConversion->toBaseUnit($product, $unitId, $validated['qty']);

                $availableStock = $warehouseId
                    ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                    : (int) $product->stock;

                if ($availableStock < $baseQty) {
                    return redirect()->back()->withErrors(['message' => 'Stok tidak mencukupi.'])->with('error', 'Stok tidak mencukupi.');
                }
            }

            $sellPrice = $unitConversion->getSellPrice($product, $unitId);
            $pu = $product->units()->where('unit_id', $unitId)->first();
            $conversionFactor = $pu?->pivot->conversion_factor ?? 1;
        }
        if (! isset($conversionFactor)) {
            $conversionFactor = 1;
        }

        $cart = Cart::with(['product', 'modifiers'])
            ->where('product_id', $validated['product_id'])
            ->where('cashier_id', auth()->user()->id)
            ->where('unit_id', $unitId)
            ->where('line_signature', $lineSignature)
            ->active()
            ->first();

        if ($cart) {
            $cart->increment('qty', $validated['qty']);
            // Qty modifier total per baris: tidak ikut skala qty produk.
            $cart->price = $sellPrice * $cart->qty + $modifierDelta;
            $cart->save();
        } else {
            $cart = Cart::create([
                'cashier_id' => auth()->user()->id,
                'warehouse_id' => $warehouseId,
                'product_id' => $validated['product_id'],
                'unit_id' => $unitId,
                'conversion_factor' => $conversionFactor,
                'qty' => $validated['qty'],
                'price' => $sellPrice * $validated['qty'] + $modifierDelta,
                'note' => $note,
                'line_signature' => $lineSignature,
            ]);

            $cart->modifiers()->createMany($snapshot);
        }

        return redirect()->route('transactions.index')->with('success', 'Product Added Successfully!.');
    }

    /**
     * destroyCart
     *
     * @param  mixed  $request
     * @return void
     */
    public function destroyCart($cart_id)
    {
        $cart = Cart::with('product')
            ->whereId($cart_id)
            ->where('cashier_id', auth()->user()->id)
            ->active()
            ->first();

        if ($cart) {
            $cart->delete();

            return back();
        } else {
            // Handle case where no cart is found (e.g., redirect with error message)
            return back()->withErrors(['message' => 'Cart not found']);
        }

    }

    /**
     * updateCart - Update cart item quantity
     *
     * @param  mixed  $request
     * @param  int  $cart_id
     * @return void
     */
    public function updateCart(UpdateCartRequest $request, $cart_id)
    {
        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $cart = Cart::with('product')->whereId($cart_id)
            ->where('cashier_id', auth()->user()->id)
            ->first();

        if (! $cart) {
            return response()->json([
                'success' => false,
                'message' => 'Cart item not found',
            ], 404);
        }

        $product = $cart->product;

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Produk tidak ditemukan',
            ], 404);
        }

        $cart->loadMissing('modifiers');

        $modifierDelta = (int) $cart->modifiers->sum(fn ($m) => (int) $m->price_delta * max(1, (int) ($m->qty ?? 1)));

        if ($product->is_composite) {
            $product->load('components');
        }

        if ($product->is_composite || $product->tracksStock()) {
            $unitConversion = app(UnitConversionService::class);
            $baseQty = $product->is_composite
                ? (int) $request->qty
                : $unitConversion->toBaseUnit($product, $cart->unit_id, $request->qty);

            // Komposit tidak punya stok sendiri: ketersediaan diturunkan
            // dari stok komponen di gudang shift.
            $availableStock = $product->is_composite
                ? $product->compositeStock($warehouseId)
                : ($warehouseId
                    ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                    : (int) $product->stock);

            if ($availableStock !== null && $availableStock < $baseQty) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stok tidak mencukupi. Tersedia: '.$availableStock,
                ], 422);
            }
        }

        $baseUnitPrice = $product->is_composite
            ? $product->compositeSellPrice()
            : app(UnitConversionService::class)->getSellPrice($product, $cart->unit_id);

        $cart->qty = $request->qty;
        $cart->price = $baseUnitPrice * $request->qty + $modifierDelta;
        $cart->save();

        return back()->with('success', 'Quantity updated successfully');
    }

    /**
     * holdCart - Hold current cart items for later
     *
     * @return JsonResponse
     */
    public function holdCart(HoldCartRequest $request)
    {
        $userId = auth()->user()->id;

        // Get active cart items
        $activeCarts = Cart::where('cashier_id', $userId)
            ->active()
            ->get();

        if ($activeCarts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Keranjang kosong, tidak ada yang bisa ditahan',
            ], 422);
        }

        // Generate unique hold ID
        $holdId = 'HOLD-'.strtoupper(uniqid());
        $label = $request->label ?: 'Transaksi '.now()->format('H:i');

        // Mark all active cart items as held
        Cart::where('cashier_id', $userId)
            ->active()
            ->update([
                'hold_id' => $holdId,
                'hold_label' => $label,
                'held_at' => now(),
            ]);

        return back()->with('success', 'Transaksi ditahan: '.$label);
    }

    /**
     * resumeCart - Resume a held cart
     *
     * @param  string  $holdId
     * @return JsonResponse
     */
    public function resumeCart($holdId)
    {
        $userId = auth()->user()->id;

        // Check if there are any active carts (not held)
        $activeCarts = Cart::where('cashier_id', $userId)
            ->active()
            ->count();

        if ($activeCarts > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Selesaikan atau tahan transaksi aktif terlebih dahulu',
            ], 422);
        }

        // Get held carts
        $heldCarts = Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->get();

        if ($heldCarts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi ditahan tidak ditemukan',
            ], 404);
        }

        // Resume by clearing hold info
        Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->update([
                'hold_id' => null,
                'hold_label' => null,
                'held_at' => null,
            ]);

        return back()->with('success', 'Transaksi dilanjutkan');
    }

    /**
     * clearHold - Delete a held cart
     *
     * @param  string  $holdId
     * @return JsonResponse
     */
    public function clearHold($holdId)
    {
        $userId = auth()->user()->id;

        $deleted = Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->delete();

        if ($deleted === 0) {
            return request()->wantsJson()
                ? response()->json([
                    'success' => false,
                    'message' => 'Transaksi ditahan tidak ditemukan',
                ], 404)
                : back()->with('error', 'Transaksi ditahan tidak ditemukan');
        }

        if (request()->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Transaksi ditahan berhasil dihapus',
            ]);
        }

        return back()->with('success', 'Transaksi ditahan berhasil dihapus');
    }

    /**
     * getHeldCarts - Get all held carts for current user
     *
     * @return JsonResponse
     */
    public function getHeldCarts()
    {
        $userId = auth()->user()->id;

        $heldCarts = Cart::with('product:id,title,sell_price,image')
            ->where('cashier_id', $userId)
            ->held()
            ->get()
            ->groupBy('hold_id')
            ->map(function ($items, $holdId) {
                $first = $items->first();

                return [
                    'hold_id' => $holdId,
                    'label' => $first->hold_label,
                    'held_at' => $first->held_at,
                    'items_count' => $items->sum('qty'),
                    'total' => $items->sum('price'),
                    'items' => $items->map(fn ($item) => [
                        'id' => $item->id,
                        'product' => $item->product,
                        'qty' => $item->qty,
                        'price' => $item->price,
                    ]),
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'held_carts' => $heldCarts,
        ]);
    }

    /**
     * store
     *
     * @param  mixed  $request
     * @return void
     */
    public function store(Request $request, PaymentGatewayManager $paymentGatewayManager)
    {
        $isPayLater = $request->boolean('pay_later');
        $paymentGateway = $isPayLater ? null : $request->input('payment_gateway');
        if ($paymentGateway) {
            $paymentGateway = strtolower($paymentGateway);
        }
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->load('warehouse.outlet');
        $outlet = $activeShift?->warehouse?->outlet;
        $orderType = in_array($request->input('order_type'), OrderType::values(), true)
            ? $request->input('order_type')
            : null;
        $note = trim((string) $request->input('note', '')) ?: null;

        // Kegagalan sebelum checkout harus berupa validation errors
        // (withErrors), bukan hanya flash 'error': Inertia hanya memicu
        // onError untuk errors bag, flash saja membuat frontend
        // menganggap checkout berhasil padahal transaksi tidak tersimpan.
        if ($isPayLater && ! $request->filled('due_date')) {
            return redirect()
                ->route('transactions.index')
                ->withErrors(['due_date' => 'Tanggal jatuh tempo wajib diisi untuk nota barang.'])
                ->with('error', 'Tanggal jatuh tempo wajib diisi untuk nota barang.');
        }

        // ponytail: piutang wajib punya customer; walk-in (null) sah untuk transaksi biasa
        if ($isPayLater && ! $request->filled('customer_id')) {
            return redirect()
                ->route('transactions.index')
                ->withErrors(['customer_id' => 'Nota barang memerlukan pelanggan.'])
                ->with('error', 'Nota barang memerlukan pelanggan.');
        }

        $paymentSetting = null;
        if ($paymentGateway) {
            $paymentSetting = PaymentSetting::forOutlet($outlet);

            $gatewayReady = $paymentSetting && ($paymentGateway === 'qris'
                ? $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_QRIS, $outlet)
                    || $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS, $outlet)
                    || $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_XENDIT, $outlet)
                : $paymentSetting->isGatewayReady($paymentGateway, $outlet));

            if (! $gatewayReady) {
                return redirect()
                    ->route('transactions.index')
                    ->withErrors(['payment_gateway' => 'Gateway pembayaran belum dikonfigurasi.'])
                    ->with('error', 'Gateway pembayaran belum dikonfigurasi.');
            }

            // Transfer bank manual: rekening tujuan wajib ada, aktif, dan
            // berlaku untuk outlet shift ini (sama seperti daftar di POS).
            if ($paymentGateway === PaymentSetting::GATEWAY_BANK_TRANSFER) {
                $bankAccount = $request->filled('bank_account_id')
                    ? BankAccount::where('id', $request->integer('bank_account_id'))
                        ->active()->forOutlet($outlet)->first()
                    : null;

                if (! $bankAccount) {
                    return redirect()
                        ->route('transactions.index')
                        ->withErrors(['bank_account_id' => 'Rekening tujuan transfer wajib dipilih.'])
                        ->with('error', 'Rekening tujuan transfer wajib dipilih.');
                }
            }
        }

        $tenderInput = is_array($request->input('tenders')) ? $request->input('tenders') : [];
        $useTenders = ! $isPayLater && $tenderInput !== [];
        // ponytail: legacy single-method path kept — split tenders only activate when payload has tenders[]
        $isCashPayment = empty($paymentGateway) && ! $isPayLater && ! $useTenders;
        $cashAmount = $isCashPayment ? max(0, (int) $request->cash) : 0;

        $context = new CheckoutContext(
            userId: $request->user()->id,
            customer: $request->filled('customer_id') ? Customer::find($request->integer('customer_id')) : null,
            voucher: $request->filled('customer_voucher_id') ? CustomerVoucher::find($request->integer('customer_voucher_id')) : null,
            manualDiscount: max(0, (int) $request->input('discount', 0)),
            shippingCost: max(0, (int) $request->input('shipping_cost', 0)),
            requestedRedeemPoints: max(0, (int) $request->input('redeem_points', 0)),
            isPayLater: $isPayLater,
            dueDate: $request->input('due_date'),
            orderType: $orderType,
            note: $note,
            customerNpwp: $request->input('customer_npwp'),
            isCashPayment: $isCashPayment,
            cashAmount: $cashAmount,
            paymentGateway: $paymentGateway,
            useTenders: $useTenders,
            tenderInput: $tenderInput,
            outlet: $outlet,
            bankAccountId: $request->input('bank_account_id'),
            fields: is_array($request->input('fields')) ? $request->input('fields') : null,
        );

        $result = $this->checkoutService->execute($context);

        if ($result->needsDiscountApproval) {
            $result->transaction->update([
                'discount_approval_status' => 'pending',
                'payment_status' => 'pending_approval',
            ]);

            DiscountApprovalLog::create([
                'transaction_id' => $result->transaction->id,
                'cashier_id' => $request->user()->id,
                'requested_discount' => $result->appliedManualDiscount,
                'status' => 'pending',
            ]);

            return redirect()
                ->route('transactions.print', $result->transaction->invoice)
                ->with('info', 'Transaksi menunggu approval supervisor.');
        }

        if ($useTenders) {
            $gatewayTenders = $result->transaction->tenders()
                ->whereIn('method', [TransactionTender::METHOD_MIDTRANS, TransactionTender::METHOD_XENDIT, TransactionTender::METHOD_QRIS])
                ->where(fn ($q) => $q->where('payment_status', TransactionTender::STATUS_PENDING)
                    ->orWhere(fn ($q2) => $q2->where('method', TransactionTender::METHOD_QRIS)->whereNull('qr_string')))
                ->get();

            try {
                foreach ($gatewayTenders as $tender) {
                    $response = $paymentGatewayManager->createTenderPayment(
                        $result->transaction,
                        $tender,
                        $paymentSetting ?? PaymentSetting::forOutlet($outlet),
                    );

                    $tender->update([
                        'payment_reference' => $response['reference'] ?? null,
                        'payment_url' => $response['payment_url'] ?? null,
                        'qr_string' => $response['qr_string'] ?? null,
                    ]);
                }

                if ($gatewayTenders->count() === 1) {
                    $result->transaction->update($gatewayTenders->first()->only(['payment_reference', 'payment_url', 'qr_string']));
                }
            } catch (PaymentGatewayException $exception) {
                return redirect()
                    ->route('transactions.print', $result->transaction->invoice)
                    ->with('error', $exception->getMessage());
            }
        } elseif ($paymentGateway && $paymentGateway !== PaymentSetting::GATEWAY_BANK_TRANSFER) {
            // Transfer bank manual tidak punya charge gateway; transaksi
            // tersimpan pending sampai pembayaran dikonfirmasi kasir.
            try {
                $paymentResponse = $paymentGateway === 'qris'
                    ? $paymentGatewayManager->createQrisPayment($result->transaction, $paymentSetting)
                    : $paymentGatewayManager->createPayment($result->transaction, $paymentGateway, $paymentSetting);

                $result->transaction->update([
                    'payment_reference' => $paymentResponse['reference'] ?? null,
                    'payment_url' => $paymentResponse['payment_url'] ?? null,
                    'qr_string' => $paymentResponse['qr_string'] ?? null,
                ]);
            } catch (PaymentGatewayException $exception) {
                return redirect()
                    ->route('transactions.print', $result->transaction->invoice)
                    ->with('error', $exception->getMessage());
            }
        }

        return to_route('transactions.print', $result->transaction->invoice);
    }

    public function print(Request $request, $invoice)
    {
        $transaction = $this->transactionIndexQuery->findByInvoice($invoice, [
            'details.product',
            // Modifier/add-on harus ikut: tanpa ini ThermalReceipt,
            // invoice, dan data Bluetooth tidak menampilkan modifier.
            'details.modifiers',
            'details.pricingRule',
            'cashier',
            'customer',
            'receivable',
            'bankAccount',
            'tenders',
            'adjustments',
            'warehouse.outlet',
        ]);
        abort_unless($transaction, 404);
        $this->ensureTransactionAccess($request, $transaction, 'print');

        // QR QRIS disematkan sebagai data URI SVG di payload halaman agar
        // tampil bersama konten/barcode di paint pertama; <img> endpoint
        // transactions.qr ter-fetch async sehingga muncul belakangan.
        $qrisTender = $transaction->tenders->first(
            fn ($tender) => $tender->method === 'qris' && filled($tender->qr_string)
        );
        $qrString = $transaction->qr_string ?: $qrisTender?->qr_string;
        if (filled($qrString)) {
            $transaction->setAttribute('qr_svg', 'data:image/svg+xml;base64,'.base64_encode(
                (string) QrCode::format('svg')->size(600)->margin(2)->generate($qrString)
            ));
        }

        return Inertia::render('Dashboard/Transactions/Print', [
            'transaction' => $transaction,
            // Header dari outlet transaksi (bukan outlet aktif user).
            'receiptSettings' => app(ReceiptDisplayService::class)
                ->sharedForOutlet($transaction->warehouse?->outlet),
        ]);
    }

    /**
     * Kirim manual struk 58mm ke WhatsApp pelanggan dari halaman print.
     * Endpoint JSON (dipanggil via axios); hasil sukses/gagal selalu
     * tercatat di log pengiriman WhatsApp.
     */
    public function sendWhatsappReceipt(Request $request, $invoice, WhatsappReceiptService $receiptService)
    {
        // Nomor pelanggan tersimpan sebagai bigInteger, jadi modal bisa
        // mengirim target sebagai angka JSON (82317687359) bukan string.
        // Cast aman dulu agar tidak gagal validasi "must be a string".
        if (is_numeric($request->input('target'))) {
            $request->merge(['target' => (string) (int) $request->input('target')]);
        }

        $validated = $request->validate([
            'target' => ['nullable', 'string', 'max:32'],
        ], [
            'target.string' => 'Nomor WhatsApp tidak valid. Isi nomor yang benar, contoh 0812xxxxxxx.',
            'target.max' => 'Nomor WhatsApp terlalu panjang. Isi nomor yang benar, contoh 0812xxxxxxx.',
        ]);

        $transaction = $this->transactionIndexQuery->findByInvoice($invoice, [
            'customer',
            'warehouse.outlet',
        ]);
        abort_unless($transaction, 404);
        $this->ensureTransactionAccess($request, $transaction, 'print');

        $result = $receiptService->sendForTransaction(
            $transaction,
            WhatsappReceiptLog::TYPE_MANUAL,
            $validated['target'] ?? null,
        );

        if ($request->header('X-Inertia')) {
            return back()->with(
                $result['status'] ? 'success' : 'error',
                $result['message']
            );
        }

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
        ]);
    }

    public function status(Request $request, $invoice)
    {
        $transaction = $this->transactionIndexQuery->findByInvoice($invoice);
        abort_unless($transaction, 404);
        $this->ensureTransactionAccess($request, $transaction);

        return response()->json([
            'payment_status' => $transaction->payment_status?->value,
        ]);
    }

    public function qrisImage(Request $request, $invoice)
    {
        $transaction = $this->transactionIndexQuery->findByInvoice($invoice, ['tenders']);
        abort_unless($transaction, 404);
        $this->ensureTransactionAccess($request, $transaction);

        $qrisTender = $transaction->tenders->first(
            fn ($tender) => $tender->method === 'qris' && filled($tender->qr_string)
        );
        $qrString = $transaction->qr_string ?: $qrisTender?->qr_string;
        abort_unless(filled($qrString), 404);

        $headers = ['Content-Type' => 'image/svg+xml'];

        if ($request->boolean('download')) {
            // Unduh hanya untuk QRIS Dinamis (manual statis->dinamis):
            // metode/tender qris tanpa payment_url gateway. QR dari
            // Midtrans/Xendit selalu punya payment_url, jadi tidak diunduh.
            $isQrisDinamis = ($transaction->payment_method === 'qris' || $qrisTender)
                && blank($transaction->payment_url)
                && blank($qrisTender?->payment_url);
            abort_unless($isQrisDinamis, 404);

            $headers['Content-Disposition'] = 'attachment; filename="qris-'.$transaction->invoice.'.svg"';
        }

        $svg = QrCode::format('svg')->size(600)->margin(2)->generate($qrString);

        return response($svg, 200, $headers);
    }

    /**
     * Display transaction history.
     */
    public function history(Request $request)
    {
        return Inertia::render('Dashboard/Transactions/History', $this->transactionIndexQuery->history(
            $request->user(),
            $this->historyFilters($request),
            $this->perPage(),
        ));
    }

    /**
     * Unduh Riwayat Transaksi sebagai .xlsx. Filter yang dipakai sama
     * persis dengan halaman (invoice, periode, gudang); tanpa filter
     * berarti semua transaksi yang boleh dilihat user.
     */
    public function exportHistory(Request $request)
    {
        $filters = $this->historyFilters($request);

        $rows = $this->transactionIndexQuery->historyExportRows($request->user(), $filters);

        return Excel::download(
            new TransactionHistoryExport($rows),
            $this->historyFileName($filters),
        );
    }

    protected function historyFilters(Request $request): array
    {
        return [
            'invoice' => $request->input('invoice'),
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'warehouse_id' => $request->input('warehouse_id'),
        ];
    }

    protected function historyFileName(array $filters): string
    {
        $start = $filters['start_date'] ?? null;
        $end = $filters['end_date'] ?? null;

        $period = $start && $end
            ? $start.'_sd_'.$end
            : ($start ? 'mulai_'.$start : ($end ? 'sampai_'.$end : 'semua'));

        return 'riwayat-transaksi-'.$period.'-'.now()->format('Ymd').'.xlsx';
    }

    /**
     * Confirm payment for bank transfer transactions
     */
    public function confirmPayment(Request $request, Transaction $transaction)
    {
        $this->ensureTransactionAccess($request, $transaction);
        if ($transaction->payment_status === PaymentStatus::Paid) {
            return redirect()
                ->back()
                ->with('error', 'Transaksi sudah dibayar.');
        }

        if ($transaction->payment_method !== 'bank_transfer') {
            return redirect()
                ->back()
                ->with('error', 'Hanya transaksi transfer bank yang dapat dikonfirmasi pembayarannya.');
        }

        if (! $transaction->bank_account_id) {
            return redirect()
                ->back()
                ->with('error', 'Transaksi transfer bank belum memiliki rekening tujuan.');
        }

        if (! in_array($transaction->payment_status, [PaymentStatus::Pending, PaymentStatus::PendingApproval], true)) {
            return redirect()
                ->back()
                ->with('error', 'Status transaksi tidak dapat dikonfirmasi saat ini.');
        }

        CurrentPasswordConfirmation::validate($request);

        $beforeStatus = $transaction->payment_status?->value;
        $transaction->update([
            'payment_status' => PaymentStatus::Paid->value,
        ]);

        $this->auditLogService->log(
            event: 'transaction.payment_confirmed',
            module: 'transactions',
            auditable: $transaction,
            description: "Pembayaran untuk invoice {$transaction->invoice} dikonfirmasi.",
            before: [
                'invoice' => $transaction->invoice,
                'payment_method' => $transaction->payment_method,
                'payment_status' => $beforeStatus,
                'bank_account_id' => $transaction->bank_account_id,
            ],
            after: [
                'invoice' => $transaction->invoice,
                'payment_method' => $transaction->payment_method,
                'payment_status' => 'paid',
                'bank_account_id' => $transaction->bank_account_id,
            ],
            meta: [
                'invoice' => $transaction->invoice,
                'bank_account_id' => $transaction->bank_account_id,
            ],
        );

        return redirect()
            ->back()
            ->with('success', "Pembayaran untuk invoice {$transaction->invoice} berhasil dikonfirmasi.");
    }

    protected function ensureTransactionAccess(Request $request, Transaction $transaction, string $ability = 'view'): void
    {
        abort_unless(Gate::forUser($request->user())->allows($ability, $transaction), 404);
    }
}
