{{--
    Struk PDF 58/80mm meniru tampilan POS lama (ThermalReceipt.jsx):
    font monospace, logo + nama toko di tengah, garis pemisah karakter,
    item "qtyx @ Rp", total, Bayar/Kembali, footer, lalu QRIS.
    Data tetap dari sistem baru: header Profil Toko, toggle
    settings printer, footer text, kolom tambahan snapshot, voucher,
    QRIS Dinamis. Urutan footer dipertahankan: QRIS -> footer -> barcode
    paling bawah tanpa kode TRX di dekat barcode.
    $size: '58' | '80'
--}}
@php
    $is58 = ($size ?? '80') === '58';
    // POS lama: 80mm garis "=" 32 + "-" 32; 58mm garis "-" 24 untuk semua.
    $line = $is58 ? str_repeat('-', 24) : str_repeat('=', 32);
    $dash = $is58 ? str_repeat('-', 24) : str_repeat('-', 32);
    // POS lama: 58mm "Rp1.000" tanpa spasi, 80mm "Rp 1.000".
    $formatPrice = fn($v) => ($is58 ? 'Rp' : 'Rp ') . number_format($v ?? 0, 0, ',', '.');
    $promoDiscount = $transaction->details->sum('discount_total');
    $voucherDiscount = $transaction->customer_voucher_discount ?? 0;
    $loyaltyDiscount = $transaction->loyalty_discount_total ?? 0;
    $taxExclusive = $transaction->tax_exclusive_total ?? $transaction->tax_total ?? 0;
    $taxInclusive = $transaction->tax_inclusive_total ?? 0;
    $subtotal = ($transaction->grand_total ?? 0) + ($transaction->discount ?? 0) - ($transaction->shipping_cost ?? 0) - $taxExclusive + ($transaction->custom_reducing_total ?? 0) - ($transaction->custom_additive_total ?? 0) + $promoDiscount + $voucherDiscount + $loyaltyDiscount;
    $discount = $transaction->discount ?? 0;
    $total = $transaction->grand_total ?? 0;
    $shipping = $transaction->shipping_cost ?? 0;
    $taxRate = $transaction->tax_rate ?? 0;
    $cash = $transaction->cash ?? 0;
    $change = $transaction->change ?? 0;
    $paymentLabels = ['qris' => 'QRIS', 'cash' => 'TUNAI', 'midtrans' => 'MIDTRANS', 'xendit' => 'XENDIT'];
    $paymentMethod = $paymentLabels[strtolower($transaction->payment_method ?? '')] ?? strtoupper($transaction->payment_method ?? 'TUNAI');
    // Bayar = uang yang benar-benar diterima. Tanpa tender, `cash` hanya
    // terisi untuk tunai: QRIS/transfer/gateway yang lunas mencatat cash
    // = 0, jadi tampilkan total (aturan yang sama dipakai halaman print
    // ThermalReceipt, Bluetooth escpos.js, dan ThermalPrintService).
    $paidAmount = $cash > 0 ? $cash : $total;
    // Tipe pesanan seperti struk Bluetooth (escpos.js): label "Tipe:",
    // nilai dari order_type, hanya tampil bila ada.
    $orderTypeLabel = $transaction->order_type?->label();
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 0; }
        /* POS lama: font-mono text-xs leading-tight; print 80mm 10pt padding 2mm,
           58mm 9pt. Padding layar lama 80mm 4mm / 58mm 2mm. */
        body {
            font-family: 'Courier New', Courier, monospace;
            margin: 0;
            padding: {{ $is58 ? '2mm' : '2mm 4mm' }};
            font-size: {{ $is58 ? '9pt' : '10pt' }};
            line-height: 1.25;
            color: #000;
        }
        .center { text-align: center; }
        .bold { font-weight: bold; }
        .store-name { font-size: 11pt; font-weight: bold; }
        .total-row { font-size: 11pt; font-weight: bold; }
        .small { font-size: {{ $is58 ? '7.5pt' : '8.5pt' }}; }
.sep { text-align: center; margin: 2px 0; white-space: nowrap; overflow: hidden; }
        table.rows { width: 100%; border-collapse: collapse; }
        table.rows td { padding: 0; vertical-align: top; }
        table.rows td.r { text-align: right; white-space: nowrap; }
        .item { margin-bottom: 4px; }
        .item-name { font-weight: bold; }
        .indent { padding-left: 8px; }
        .logo img {
            max-height: {{ $is58 ? '30mm' : '40mm' }};
            max-width: {{ $is58 ? '50mm' : '60mm' }};
        }
        /* QR QRIS diperbesar, tetap muat kertas: 58mm->42mm, 80mm->48mm */
        .qris img { width: {{ $is58 ? '42mm' : '48mm' }}; height: {{ $is58 ? '42mm' : '48mm' }}; }
        .barcode img { height: {{ $is58 ? '24px' : '28px' }}; width: 90%; }
    </style>
</head>
<body>
    @if(($receipt['receipt_show_logo'] ?? true) && !empty($store['logo_data']))
        <div class="center logo" style="margin-bottom:6px;"><img src="{{ $store['logo_data'] }}" alt="Logo"></div>
    @endif
    @if($receipt['receipt_show_store_name'] ?? true)
        <div class="center" style="margin-bottom:6px;"><span class="store-name">{{ $store['name'] }}</span></div>
    @endif
    {{-- Header Profil Toko (pengganti header_text POS lama); telepon satu, nomor toko --}}
    <div class="center">
        @if(($receipt['receipt_show_store_address'] ?? true) && $store['address'])<div>{{ $store['address'] }}</div>@endif
        @if(($receipt['receipt_show_store_phone'] ?? true) && $store['phone'])<div>Telp: {{ $store['phone'] }}</div>@endif
        @if(($receipt['receipt_show_store_email'] ?? true) && $store['email'])<div>Email: {{ $store['email'] }}</div>@endif
        @if(($receipt['receipt_show_store_website'] ?? true) && $store['website'])<div>{{ $store['website'] }}</div>@endif
    </div>

    <div class="sep">{{ $line }}</div>

    <table class="rows">
        <tr><td>No:</td><td class="r">{{ $transaction->invoice }}</td></tr>
        <tr><td>Tgl:</td><td class="r">{{ \Carbon\Carbon::parse($transaction->created_at)->setTimezone($timezone ?? 'Asia/Jakarta')->format('d/m/Y H:i') }}</td></tr>
        <tr><td>Kasir:</td><td class="r">{{ $transaction->cashier->name ?? '-' }}</td></tr>
        <tr><td>Pelanggan:</td><td class="r">{{ $transaction->customer->name ?? 'Umum' }}</td></tr>
        @if($orderTypeLabel)
            <tr><td>Tipe:</td><td class="r">{{ $orderTypeLabel }}</td></tr>
        @endif
    </table>

    <div class="sep">{{ $line }}</div>

    @foreach($transaction->details as $item)
        @php
            $qty = max(1, $item->qty);
            $itemTotal = $item->price;
            $unit = $item->unit_price ?: ($qty ? $itemTotal / $qty : $itemTotal);
        @endphp
        <div class="item">
            <div class="item-name">{{ $item->product->title ?? 'Produk' }}</div>
            @foreach ($item->modifiers as $modifier)
                <div class="small indent">+ {{ $modifier->name }}@if ((int) ($modifier->qty ?? 1) > 1) x{{ (int) $modifier->qty }} @endif @if ((int) $modifier->price_delta !== 0) ({{ (int) $modifier->price_delta > 0 ? '+' : '-' }}Rp{{ number_format(abs((int) $modifier->price_delta) * max(1, (int) ($modifier->qty ?? 1)), 0, ',', '.') }}) @endif</div>
            @endforeach
            @if ($item->pricing_rule_kind === 'buy_x_get_y' && (int) $item->discount_total > 0)
                {{-- Item get tidak tersimpan sebagai detail terpisah: qty gratis dari discount_total / harga dasar. --}}
                <div class="small indent">+ Hadiah promo: {{ min($qty, max(1, (int) $item->base_unit_price > 0 ? (int) round($item->discount_total / $item->base_unit_price) : $qty)) }}x GRATIS</div>
            @endif
            @if ($item->note)
                <div class="small indent"><i>Catatan: {{ $item->note }}</i></div>
            @endif
            @if($item->discount_total > 0 && ($item->pricing_group_label || $item->pricing_rule_name))
                <table class="rows small">
                    <tr><td>Promo: {{ $item->pricing_group_label ?: $item->pricing_rule_name }}</td><td class="r">{{ $formatPrice($item->base_unit_price) }}</td></tr>
                </table>
            @endif
            <table class="rows">
                <tr><td>{{ $qty }}x @ {{ $formatPrice($unit) }}</td><td class="r">{{ $formatPrice($itemTotal) }}</td></tr>
            </table>
        </div>
    @endforeach

    <div class="sep">{{ $dash }}</div>

    <table class="rows">
        <tr><td>Subtotal</td><td class="r">{{ $formatPrice($subtotal) }}</td></tr>
        @if($promoDiscount > 0)
            <tr><td>Promo</td><td class="r">-{{ $formatPrice($promoDiscount) }}</td></tr>
        @endif
        @if($discount > 0)
            <tr><td>Diskon</td><td class="r">-{{ $formatPrice($discount) }}</td></tr>
        @endif
        @if($voucherDiscount > 0)
            <tr><td>Voucher</td><td class="r">-{{ $formatPrice($voucherDiscount) }}</td></tr>
        @endif
        @if($loyaltyDiscount > 0)
            <tr><td>Redeem Poin</td><td class="r">-{{ $formatPrice($loyaltyDiscount) }}</td></tr>
        @endif
        @foreach($transaction->adjustments ?? [] as $adjustment)
            <tr><td>{{ $adjustment->field_name }}</td><td class="r">{{ $adjustment->field_type === 'subtract' ? '-' : '+' }}{{ $formatPrice($adjustment->amount) }}</td></tr>
        @endforeach
        @if($shipping > 0)
            <tr><td>Ongkir</td><td class="r">{{ $formatPrice($shipping) }}</td></tr>
        @endif
        @if($taxExclusive > 0)
            <tr><td>Pajak (PPN {{ number_format($taxRate, 0) }}%)</td><td class="r">+{{ $formatPrice($taxExclusive) }}</td></tr>
        @endif
        @if($taxInclusive > 0)
            <tr><td>Termasuk PPN {{ number_format($taxRate, 0) }}%</td><td class="r">{{ $formatPrice($taxInclusive) }}</td></tr>
        @endif
        <tr class="total-row"><td>TOTAL</td><td class="r">{{ $formatPrice($total) }}</td></tr>
    </table>

    <table class="rows" style="margin-top:4px;">
        <tr><td>Bayar ({{ $paymentMethod }})</td><td class="r">{{ $formatPrice($paidAmount) }}</td></tr>
        @if($change > 0)
            <tr class="bold"><td>Kembali</td><td class="r">{{ $formatPrice($change) }}</td></tr>
        @endif
    </table>

    <div class="sep">{{ $line }}</div>

    <div class="center">
        @if(!empty($qris))
            <div class="bold" style="margin:8px 0 4px;">Scan QRIS !</div>
            <div class="qris"><img src="{{ $qris }}" alt="QRIS"></div>
            <div>{{ $formatPrice($total) }}</div>
            <div class="small" style="margin-top:2px;">Pembayaran Non Tunai</div>
        @endif
        @if(!empty($receipt['footer_text']))
            <div style="white-space:pre-wrap; margin-top:6px;">{{ $receipt['footer_text'] }}</div>
        @else
            <div style="margin-top:6px;">Terima kasih!</div>
        @endif
        @if($receipt['receipt_show_barcode'] ?? true)
            <div class="barcode" style="margin-top:6px;"><img src="{{ $barcode }}" alt="barcode"></div>
        @endif
    </div>
</body>
</html>
