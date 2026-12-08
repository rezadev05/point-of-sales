import { formatCurrency, formatDate, formatTime } from "@/Utils/format";
import InvoiceBarcode from "@/Components/Receipt/InvoiceBarcode";

/**
 * ThermalReceipt - Receipt template optimized for thermal printers (58mm/80mm)
 *
 * Features:
 * - Monospace font for alignment
 * - Fixed width for thermal paper
 * - No colors (thermal printers are B&W)
 * - Simple lines using dashes
 * - Compact layout
 */
export default function ThermalReceipt({
    transaction,
    storeName = "Dikasir",
    storeAddress = "",
    storePhone = "",
    storeEmail = "",
    storeWebsite = "",
    storeLogo = null,
    receiptSettings = null,
    paperSize = "80mm",
}) {
    const is58 = paperSize === "58mm";
    const widthMm = is58 ? 58 : 80;
    const items = transaction?.details ?? [];
    const promoDiscount = items.reduce(
        (sum, item) => sum + Number(item.discount_total || 0),
        0
    );
    const loyaltyDiscount = Number(transaction?.loyalty_discount_total || 0);
    const voucherDiscount = Number(
        transaction?.customer_voucher_discount || 0
    );

    // PPN exclusive ditambah ke total; inclusive sudah termasuk
    // harga produk (hanya keterangan). Transaksi lama tanpa
    // rincian diperlakukan exclusive seperti sebelumnya.
    const taxExclusive = Number(
        transaction?.tax_exclusive_total ?? transaction?.tax_total ?? 0
    );
    const taxInclusive = Number(transaction?.tax_inclusive_total ?? 0);
    // Calculate totals
    const subtotal =
        (transaction?.grand_total || 0) +
        (transaction?.discount || 0) -
        (transaction?.shipping_cost || 0) -
        taxExclusive +
        Number(transaction?.custom_reducing_total || 0) -
        Number(transaction?.custom_additive_total || 0) +
        promoDiscount +
        loyaltyDiscount +
        voucherDiscount;
    const adjustments = transaction?.adjustments ?? [];
    const discount = transaction?.discount || 0;
    const total = transaction?.grand_total || 0;
    const shipping = transaction?.shipping_cost || 0;
    const cash = transaction?.cash || 0;
    const change = transaction?.change || 0;

    const paymentLabels = {
        cash: "TUNAI",
        bank_transfer: "TRANSFER BANK",
        midtrans: "MIDTRANS",
        xendit: "XENDIT",
        qris: "QRIS",
        split: "SPLIT PEMBAYARAN",
    };
    // Bayar = uang yang benar-benar diterima. Tanpa tender, `cash` hanya
    // terisi untuk tunai: QRIS Dinamis/transfer/gateway yang lunas
    // mencatat cash = 0, jadi tampilkan grand_total (aturan yang sama
    // dipakai Bluetooth di escpos.js dan ThermalPrintService).
    const paidAmount = cash > 0 ? cash : total;
    const paymentMethod =
        paymentLabels[transaction?.payment_method?.toLowerCase()] || "TUNAI";
    // Tipe pesanan seperti struk Bluetooth (escpos.js): label "Tipe:",
    // nilai dari order_type, hanya tampil bila ada.
    const orderTypeLabels = {
        in_store: "Di Tempat",
        takeaway: "Bawa Pulang",
        delivery: "Diantar",
    };
    const orderTypeLabel =
        orderTypeLabels[transaction?.order_type] ?? transaction?.order_type;

    // Garis pemisah gaya POS lama. Ukuran font dihitung dari lebar konten:
    // 80mm: (80 - 2*4mm) / 32 karakter; 58mm: (58 - 2*2mm) / 24 karakter.
    // Keduanya 2,25mm per karakter; font mono 3,75mm (advance 0,6em)
    // membuat garis memenuhi lebar konten dan simetris di tengah.
    const line = (is58 ? "-" : "=").repeat(is58 ? 24 : 32);
    const dashLine = "-".repeat(is58 ? 24 : 32);
    const separatorClassName =
        "receipt-separator overflow-hidden text-center leading-none whitespace-nowrap";
    const separatorStyle = { fontSize: "3.75mm" };
    const qrisValue = transaction?.qr_string || transaction?.tenders?.find((t) => t.method === "qris")?.qr_string || null;
    // Barcode CODE128 asli (bisa discan). Lebar bar disesuaikan kertas:
    // 58mm muat ~54mm konten, 80mm muat ~72mm konten.
    const barcodeWidth = is58 ? 1 : 1.2;

    return (
        <div
            className="thermal-receipt bg-white font-mono text-xs leading-tight text-black [&_*]:text-black"
            style={{
                width: `${widthMm}mm`,
                padding: is58 ? "2mm" : "4mm",
                colorScheme: "light",
            }}
        >
            {/* Store Header */}
            {/* Header Profil Toko, tiap elemen bisa disembunyikan */}
            <div className="text-center mb-2">
                {receiptSettings?.showLogo !== false && storeLogo && (
                    // decoding="sync" seperti QR: gambar didecode sebelum
                    // paint pertama supaya tidak kosong saat window.print()
                    // dipanggil sebelum logo selesai dimuat.
                    <img src={storeLogo} alt="Logo" decoding="sync" className="mx-auto mb-1 max-h-12 object-contain grayscale" />
                )}
                {receiptSettings?.showStoreName !== false && (
                    <p className="text-sm font-bold">{storeName}</p>
                )}
                {receiptSettings?.showStoreAddress !== false && storeAddress && <p className="text-xs">{storeAddress}</p>}
                {receiptSettings?.showStorePhone !== false && storePhone && <p className="text-xs">Telp: {storePhone}</p>}
                {receiptSettings?.showStoreEmail !== false && storeEmail && <p className="text-xs">Email: {storeEmail}</p>}
                {receiptSettings?.showStoreWebsite !== false && storeWebsite && <p className="text-xs">{storeWebsite}</p>}
            </div>

            <div className={separatorClassName} style={separatorStyle}>{line}</div>

            {/* Invoice Info */}
            <div className="my-1">
                <div className="flex justify-between">
                    <span>No:</span>
                    <span>{transaction?.invoice}</span>
                </div>
                <div className="flex justify-between">
                    <span>Tgl:</span>
                    <span>{formatDate(transaction?.created_at, { day: "2-digit", month: "2-digit", year: "numeric", timeZone: receiptSettings?.timezone || "Asia/Jakarta" })}, {formatTime(transaction?.created_at, { timeZone: receiptSettings?.timezone || "Asia/Jakarta" })}</span>
                </div>
                <div className="flex justify-between">
                    <span>Kasir:</span>
                    <span>{transaction?.cashier?.name || "-"}</span>
                </div>
                <div className="flex justify-between">
                    <span>Pelanggan:</span>
                    <span>{transaction?.customer?.name || "Umum"}</span>
                </div>
                {orderTypeLabel && (
                    <div className="flex justify-between">
                        <span>Tipe:</span>
                        <span>{orderTypeLabel}</span>
                    </div>
                )}
            </div>

            <div className={separatorClassName} style={separatorStyle}>{line}</div>

            {/* Items */}
            <div className="my-1">
                {items.map((item, index) => {
                    const qty = Number(item.qty) || 1;
                    const itemTotal = Number(item.price) || 0;
                    const unitPrice =
                        Number(item.unit_price || 0) || itemTotal / qty;
                    const baseUnitPrice =
                        Number(item.base_unit_price || 0) || unitPrice;

                    return (
                        <div key={item.id || index} className="mb-1">
                            <p className="font-medium truncate">
                                {item.product?.title}
                            </p>
                            {(item.modifiers || []).map((modifier, modifierIndex) => (
                                <p key={modifier.id || modifierIndex} className="text-[10px] pl-2">
                                    + {modifier.name}
                                    {Number(modifier.qty || 1) > 1 ? ` x${Number(modifier.qty)}` : ""}
                                    {Number(modifier.price_delta || 0) !== 0
                                        ? ` (${Number(modifier.price_delta) > 0 ? "+" : "-"}${formatCurrency(Math.abs(Number(modifier.price_delta)) * Math.max(1, Number(modifier.qty || 1)))})`
                                        : ""}
                                </p>
                            ))}
                            {item.pricing_rule_kind === "buy_x_get_y" &&
                                Number(item.discount_total || 0) > 0 && (
                                    <p className="text-[10px] pl-2">
                                        + Hadiah promo:{" "}
                                        {Math.min(
                                            qty,
                                            Math.max(
                                                1,
                                                baseUnitPrice > 0
                                                    ? Math.round(
                                                          Number(item.discount_total) /
                                                              baseUnitPrice
                                                      )
                                                    : qty
                                            )
                                        )}
                                        x GRATIS
                                    </p>
                                )}
                            {item.note && (
                                <p className="text-[10px] italic pl-2">Catatan: {item.note}</p>
                            )}
                            {Number(item.discount_total || 0) > 0 &&
                                baseUnitPrice > unitPrice && (
                                    <div className="flex justify-between text-[10px] text-black">
                                        <span>
                                            Promo:{" "}
                                            {item.pricing_group_label ||
                                                item.pricing_rule_name ||
                                                "Promo"}
                                        </span>
                                        <span>{formatCurrency(baseUnitPrice)}</span>
                                    </div>
                                )}
                            <div className="flex justify-between">
                                <span>
                                    {qty}x @ {formatCurrency(unitPrice)}
                                </span>
                                <span>{formatCurrency(itemTotal)}</span>
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className={separatorClassName} style={separatorStyle}>{dashLine}</div>

            {/* Totals */}
            <div className="my-1">
                <div className="flex justify-between">
                    <span>Subtotal</span>
                    <span>{formatCurrency(subtotal)}</span>
                </div>
                {promoDiscount > 0 && (
                    <div className="flex justify-between">
                        <span>Promo</span>
                        <span>-{formatCurrency(promoDiscount)}</span>
                    </div>
                )}
                {discount > 0 && (
                    <div className="flex justify-between">
                        <span>Diskon Manual</span>
                        <span>-{formatCurrency(discount)}</span>
                    </div>
                )}
                {voucherDiscount > 0 && (
                    <div className="flex justify-between">
                        <span>Voucher</span>
                        <span>-{formatCurrency(voucherDiscount)}</span>
                    </div>
                )}
                {loyaltyDiscount > 0 && (
                    <div className="flex justify-between">
                        <span>Redeem Poin</span>
                        <span>-{formatCurrency(loyaltyDiscount)}</span>
                    </div>
                )}
                {adjustments.map((adjustment) => (
                    <div key={adjustment.id} className="flex justify-between">
                        <span>{adjustment.field_name}</span>
                        <span>
                            {adjustment.field_type === "subtract" ? "-" : "+"}
                            {formatCurrency(adjustment.amount)}
                        </span>
                    </div>
                ))}
                {shipping > 0 && (
                    <div className="flex justify-between">
                        <span>Ongkir</span>
                        <span>{formatCurrency(shipping)}</span>
                    </div>
                )}
                {taxExclusive > 0 && (
                    <div className="flex justify-between">
                        <span>PPN {Number(transaction?.tax_rate || 11).toFixed(0)}%</span>
                        <span>+{formatCurrency(taxExclusive)}</span>
                    </div>
                )}
                {taxInclusive > 0 && (
                    <div className="flex justify-between">
                        <span>Termasuk PPN {Number(transaction?.tax_rate || 11).toFixed(0)}%</span>
                        <span>{formatCurrency(taxInclusive)}</span>
                    </div>
                )}
                <div className="flex justify-between font-bold text-sm">
                    <span>TOTAL</span>
                    <span>{formatCurrency(total)}</span>
                </div>
            </div>

            <div className={separatorClassName} style={separatorStyle}>{dashLine}</div>

            {/* Payment Info */}
            <div className="my-1">
                {transaction?.tenders?.length > 0 ? (
                    transaction.tenders.map((tender) => (
                        <div key={tender.id} className="flex justify-between">
                            <span>{paymentLabels[tender.method] || tender.method}</span>
                            <span>{formatCurrency(tender.amount)}</span>
                        </div>
                    ))
                ) : (
                    <>
                        <div className="flex justify-between">
                            <span>Bayar ({paymentMethod})</span>
                            <span>{formatCurrency(paidAmount)}</span>
                        </div>
                        {change > 0 && (
                            <div className="flex justify-between font-bold">
                                <span>Kembali</span>
                                <span>{formatCurrency(change)}</span>
                            </div>
                        )}
                    </>
                )}
            </div>

            <div className={separatorClassName} style={separatorStyle}>{line}</div>

            {qrisValue && (
                <div className="text-center my-2">
                    <p className="text-xs font-bold mb-1">Scan QRIS !</p>
                    {/* qr_svg = data URI dari server: tampil di paint pertama
                        bersama barcode/konten, tanpa fetch endpoint QR yang
                        async. Fallback endpoint tetap ada; ruang persegi
                        direserve (width=height) agar tidak ada layout shift. */}
                    <img
                        src={
                            transaction?.qr_svg ||
                            route("transactions.qr", transaction.invoice)
                        }
                        alt="QRIS"
                        decoding="sync"
                        style={{
                            width: is58 ? "42mm" : "48mm",
                            height: is58 ? "42mm" : "48mm",
                        }}
                        className="mx-auto block bg-white"
                    />
                    <p className="text-xs">{formatCurrency(total)}</p>
                    <p className="text-[10px]">Pembayaran Non Tunai</p>
                </div>
            )}

            {/* Footer */}
            <div className="text-center mt-2">
                {receiptSettings?.footerText ? (
                    <p className="text-xs whitespace-pre-wrap">{receiptSettings.footerText}</p>
                ) : (
                    <>
                        <p className="text-xs">Terima kasih</p>
                        <p className="text-xs">Barang yang sudah dibeli</p>
                        <p className="text-xs">tidak dapat ditukar/dikembalikan</p>
                    </>
                )}
                {receiptSettings?.showBarcode !== false && (
                    // Tanpa nomor transaksi di bawah barcode (permintaan
                    // Reza); barcode tetap mengkodekan nomor yang sama.
                    <InvoiceBarcode value={transaction?.invoice} width={barcodeWidth} height={40} fontSize={10} displayValue={false} />
                )}
            </div>

            {/* Print-specific styles */}
            <style>{`
                @media print {
                    .thermal-receipt {
                        width: ${widthMm}mm !important;
                        margin: 0 !important;
                        padding: 2mm !important;
                        font-size: ${is58 ? 9 : 10}pt !important;
                    }
                    .thermal-receipt .receipt-separator {
                        /* Padding print 2mm: 80mm konten 76mm/32, 58mm 54mm/24. */
                        font-size: ${is58 ? "3.75mm" : "3.958mm"} !important;
                    }
                    @page {
                        size: ${widthMm}mm auto;
                        margin: 0;
                    }
                }
            `}</style>
        </div>
    );
}

/** 58mm: tampilan sama persis, hanya ukuran yang beda. */
export function ThermalReceipt58mm(props) {
    return <ThermalReceipt {...props} paperSize="58mm" />;
}
