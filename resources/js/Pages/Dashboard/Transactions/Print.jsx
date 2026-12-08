import { useEffect, useMemo, useRef, useState } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import ThermalReceipt, {
    ThermalReceipt58mm,
} from "@/Components/Receipt/ThermalReceipt";
import ShippingLabel from "@/Components/Receipt/ShippingLabel";
import PrintToolbar from "@/Components/Receipt/PrintToolbar";
import PrintInvoiceView from "@/Components/Receipt/PrintInvoiceView";
import PrintPaymentModal from "@/Components/Receipt/PrintPaymentModal";
import SendWhatsappReceiptModal from "@/Components/Receipt/SendWhatsappReceiptModal";
import { post as httpPost } from "@/Services/http";
import { useAuthorization } from "@/Utils/authorization";
import { usePasswordConfirm } from "@/Hooks/usePasswordConfirm";
import { buildReceiptBytes, drawerKickBytes, rasterizeLogoImage } from "@/Utils/escpos";
import { printViaBluetooth } from "@/Utils/bluetoothPrinter";
import toast from "react-hot-toast";
import {
    formatCurrency,
    formatDate,
    formatTime,
} from "@/Utils/format";

// Auto print Bluetooth hanya untuk transaksi yang BARU selesai: halaman
// invoice yang dibuka/dibuka kembali (dari riwayat, reload, dsb.) tidak
// boleh mencari printer. Karena checkout tidak mengirim flag khusus,
// kebaruan dinilai dari umur transaksi saat halaman pertama dibuka dan
// ditandai sekali pakai di sessionStorage per transaksi, sehingga reload
// tidak memicu lagi. Di luar itu Bluetooth hanya lewat klik tombol.
const AUTO_PRINT_MAX_AGE_MS = 2 * 60 * 1000;
const autoPrintStorageKey = (id) => `pos-auto-bluetooth-printed:${id}`;

const TENDER_LABELS = {
    cash: "Tunai",
    bank_transfer: "Transfer Bank",
    midtrans: "Midtrans",
    xendit: "Xendit",
    qris: "QRIS",
};

export default function Print({ transaction }) {
    const { printerSettings, receiptSettings } = usePage().props;
    const { can } = useAuthorization();
    const [printMode, setPrintMode] = useState("invoice");
    const [showConfirmModal, setShowConfirmModal] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);
    const [showWhatsappModal, setShowWhatsappModal] = useState(false);
    const [whatsappTarget, setWhatsappTarget] = useState("");
    const [whatsappSending, setWhatsappSending] = useState(false);
    const [whatsappResult, setWhatsappResult] = useState(null);
    const [liveStatus, setLiveStatus] = useState(
        transaction?.payment_status || "pending"
    );
    const canConfirmPayment = can("transactions-confirm-payment");
    const canPrintBluetooth = can("transactions-print-bluetooth");
    const [bluetoothPrinting, setBluetoothPrinting] = useState(false);
    const autoPrintedForRef = useRef(null);
    const autoPrintEligibleRef = useRef(null);
    const { confirmWithPassword, passwordConfirmDialog } = usePasswordConfirm();

    const showQris =
        Boolean(transaction?.qr_string) && liveStatus === "pending";

    useEffect(() => {
        if (!showQris) return undefined;
        const timer = setInterval(async () => {
            try {
                const res = await fetch(
                    route("transactions.status", transaction.invoice),
                    { headers: { Accept: "application/json" } }
                );
                const data = await res.json();
                if (data.payment_status && data.payment_status !== liveStatus) {
                    setLiveStatus(data.payment_status);
                    if (data.payment_status === "paid") {
                        toast.success("Pembayaran QRIS diterima!");
                        router.reload({ only: ["transaction"] });
                    }
                }
            } catch {
                // ignore transient network errors
            }
        }, 4000);
        return () => clearInterval(timer);
    }, [showQris, transaction?.invoice, liveStatus]);

    const items = useMemo(
        () => transaction?.details ?? [],
        [transaction?.details]
    );
    const promoDiscountTotal = useMemo(
        () =>
            items.reduce(
                (sum, item) => sum + Number(item.discount_total || 0),
                0
            ),
        [items]
    );
    const loyaltyDiscountTotal = Number(
        transaction?.loyalty_discount_total || 0
    );
    const voucherDiscountTotal = Number(
        transaction?.customer_voucher_discount || 0
    );
    const taxExclusiveTotal = Number(
        transaction?.tax_exclusive_total ?? transaction?.tax_total ?? 0
    );
    const taxInclusiveTotal = Number(transaction?.tax_inclusive_total ?? 0);
    const baseSubtotal =
        (transaction?.grand_total || 0) +
        (transaction?.discount || 0) -
        (transaction?.shipping_cost || 0) -
        taxExclusiveTotal +
        Number(transaction?.custom_reducing_total || 0) -
        Number(transaction?.custom_additive_total || 0) +
        promoDiscountTotal +
        loyaltyDiscountTotal +
        voucherDiscountTotal;

    // Header invoice/resi/struk dari OUTLET (telepon satu, nomor outlet);
    // hanya logo dari Profil Toko/logo web, sudah termasuk di payload ini.
    const storeHeader = useMemo(
        () => receiptSettings?.store || {},
        [receiptSettings]
    );
    const store = useMemo(
        () => ({
            name: storeHeader.name || "Dikasir",
            logo: storeHeader.logo || null,
            address: storeHeader.address || "",
            phone: storeHeader.phone || "",
            email: storeHeader.email || "",
            website: storeHeader.website || "",
        }),
        [storeHeader]
    );
    const timezone = receiptSettings?.timezone || "Asia/Jakarta";

    const paymentLabels = {
        cash: "Tunai",
        bank_transfer: "Transfer Bank",
        midtrans: "Midtrans",
        xendit: "Xendit",
        qris: "QRIS",
        split: "Split Pembayaran",
        pay_later: "Piutang",
    };
    const paymentMethodKey = (
        transaction?.payment_method || "cash"
    ).toLowerCase();
    const paymentMethodLabel = paymentLabels[paymentMethodKey] ?? "Tunai";

    const paymentStatuses = {
        paid: "Lunas",
        pending: transaction?.payment_method === "pay_later" ? "Belum Lunas" : "Menunggu",
        failed: "Gagal",
        expired: "Kedaluwarsa",
        unpaid: "Belum Lunas",
        partial: "Parsial",
    };
    const paymentStatusKey = (transaction?.payment_status || "").toLowerCase();
    const paymentStatusLabel =
        paymentStatuses[paymentStatusKey] ??
        (paymentMethodKey === "cash" ? "Lunas" : "Menunggu");

    const statusColors = {
        paid: "bg-success-100 text-success-700 dark:bg-success-900/50 dark:text-success-400",
        pending:
            "bg-warning-100 text-warning-700 dark:bg-warning-900/50 dark:text-warning-400",
        unpaid:
            "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-400",
        partial:
            "bg-primary-100 text-primary-700 dark:bg-primary-900/40 dark:text-primary-400",
        failed: "bg-danger-100 text-danger-700 dark:bg-danger-900/50 dark:text-danger-400",
        expired:
            "bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-400",
    };
    const paymentStatusColor =
        statusColors[paymentStatusKey] ?? statusColors.paid;

    const isNonCash = paymentMethodKey !== "cash";
    const showPaymentLink = isNonCash && transaction.payment_url;

    const receiptData = useMemo(() => {
        const orderTypeLabels = {
            in_store: "Di Tempat",
            takeaway: "Bawa Pulang",
            delivery: "Diantar",
        };
        const discountTotal =
            Number(transaction.discount || 0) +
            promoDiscountTotal +
            loyaltyDiscountTotal +
            voucherDiscountTotal;

        return {
            store_name: storeHeader.name || "Dikasir",
            store_address: storeHeader.address || "",
            store_phone: storeHeader.phone || "",
            store_email: storeHeader.email || "",
            store_website: storeHeader.website || "",
            show_store_name: receiptSettings?.showStoreName !== false,
            show_store_address: receiptSettings?.showStoreAddress !== false,
            show_store_phone: receiptSettings?.showStorePhone !== false,
            show_store_email: receiptSettings?.showStoreEmail !== false,
            show_store_website: receiptSettings?.showStoreWebsite !== false,
            show_barcode: receiptSettings?.showBarcode !== false,
            show_logo: receiptSettings?.showLogo !== false,
            store_logo: storeHeader.logo || null,
            invoice: transaction.invoice,
            created_at: `${formatDate(transaction.created_at, { day: "2-digit", month: "2-digit", year: "numeric", timeZone: timezone })}, ${formatTime(transaction.created_at, { timeZone: timezone })}`,
            cashier: transaction.cashier?.name,
            customer_name: transaction.customer?.name,
            order_type_label:
                orderTypeLabels[transaction.order_type] ?? transaction.order_type,
            items: items.map((item) => ({
                qty: Number(item.qty),
                name: item.product?.title ?? item.product?.name ?? "Item",
                price: Number(item.price),
                unit_price: Number(item.unit_price || 0) || undefined,
                base_unit_price: Number(item.base_unit_price || 0) || undefined,
                discount_total: Number(item.discount_total || 0),
                pricing_group_label: item.pricing_group_label,
                pricing_rule_name: item.pricing_rule_name,
                pricing_rule_kind: item.pricing_rule_kind,
                modifiers: item.modifiers ?? [],
                note: item.note,
            })),
            money: formatCurrency,
            subtotal: baseSubtotal,
            promo_discount_total: promoDiscountTotal,
            manual_discount_total: Number(transaction.discount || 0),
            voucher_discount_total: voucherDiscountTotal,
            loyalty_discount_total: loyaltyDiscountTotal,
            discount_total: discountTotal,
            adjustments: transaction.adjustments ?? [],
            tax_total: Number(transaction.tax_total || 0),
            tax_exclusive_total: taxExclusiveTotal,
            tax_inclusive_total: taxInclusiveTotal,
            tax_rate: Number(transaction.tax_rate || 0) || undefined,
            shipping_cost: Number(transaction.shipping_cost || 0),
            grand_total: Number(transaction.grand_total || 0),
            payment_method_label: paymentMethodLabel,
            tenders: (transaction.tenders ?? []).map((tender) => ({
                method: tender.method,
                label: TENDER_LABELS[tender.method] ?? tender.method,
                amount: Number(tender.amount || 0),
                change: Number(tender.change || 0),
            })),
            cash_received: isNonCash ? null : Number(transaction.cash || 0),
            change: Number(transaction.change || 0),
            note: transaction.note,
            footer: receiptSettings?.footerText || "Terima kasih!",
            qr_string: transaction.qr_string || transaction.tenders?.find((t) => t.method === "qris")?.qr_string || null,
        };
    }, [
        storeHeader.name,
        storeHeader.address,
        storeHeader.phone,
        storeHeader.email,
        storeHeader.website,
        storeHeader.logo,
        transaction,
        items,
        baseSubtotal,
        taxExclusiveTotal,
        taxInclusiveTotal,
        promoDiscountTotal,
        loyaltyDiscountTotal,
        voucherDiscountTotal,
        paymentMethodLabel,
        isNonCash,
        receiptSettings,
        timezone,
    ]);

    // QRIS Dinamis (manual statis->dinamis): metode/tender qris ber-qr_string
    // tanpa payment_url gateway. QR Midtrans/Xendit punya payment_url,
    // jadi tombol unduh tidak ditampilkan untuk QR gateway lain.
    const qrisTender = transaction?.tenders?.find(
        (tender) => tender.method === "qris" && tender.qr_string
    );
    const canDownloadQris = Boolean(
        (transaction?.qr_string || qrisTender?.qr_string) &&
            (paymentMethodKey === "qris" || qrisTender) &&
            !transaction?.payment_url &&
            !qrisTender?.payment_url
    );

    const kickDrawerBluetooth = async () => {
        if (isNonCash) return;
        await printViaBluetooth(drawerKickBytes()).catch((error) => {
            toast.error(`Struk tercetak, tetapi laci gagal dibuka: ${error.message}`);
        });
    };

    // Logo raster disiapkan async sebelum bytes dibangun; gagal load ->
    // struk tetap tercetak tanpa logo (bukan error).
    const withLogoRaster = async (paperSize) => {
        if (receiptSettings?.showLogo === false || !store.logo) return receiptData;
        const logoRaster = await rasterizeLogoImage(store.logo, paperSize);
        return logoRaster ? { ...receiptData, logo_raster: logoRaster } : receiptData;
    };

    // Cetak manual via Bluetooth (klik tombol): di mode struk memakai ukuran
    // mode terpilih, di mode invoice memakai ukuran kertas setting printer.
    const handleBluetoothPrint = async () => {
        if (printMode === "shipping") return;
        const paperSize =
            printMode === "thermal58"
                ? "58mm"
                : printMode === "thermal80"
                  ? "80mm"
                  : printerSettings?.paperSize || "80mm";
        setBluetoothPrinting(true);
        try {
            const data = await withLogoRaster(paperSize);
            const result = await printViaBluetooth(
                buildReceiptBytes(data, paperSize),
                { onStatus: (message) => toast.loading(message, { id: "bluetooth-print" }) }
            );
            toast.success(`Struk terkirim ke ${result.deviceName}.`, { id: "bluetooth-print" });
            await kickDrawerBluetooth();
        } catch (error) {
            toast.error(error.message || "Gagal mencetak via Bluetooth.", { id: "bluetooth-print" });
        } finally {
            setBluetoothPrinting(false);
        }
    };

    // Cetak otomatis HANYA transaksi baru berhasil + auto print aktif.
    // Membuka/membuka kembali invoice transaksi lama tidak mencari Bluetooth.
    useEffect(() => {
        if (!printerSettings?.autoPrint) return;
        if (!transaction?.details?.length) return;
        if (autoPrintedForRef.current === transaction.id) return;

        if (autoPrintEligibleRef.current === null) {
            const createdAt = new Date(transaction.created_at).getTime();
            const ageMs = Date.now() - createdAt;
            const failedStatus = ["failed", "expired", "pending_approval"].includes(
                paymentStatusKey
            );
            autoPrintEligibleRef.current =
                Number.isFinite(createdAt) &&
                ageMs >= -60 * 1000 &&
                ageMs <= AUTO_PRINT_MAX_AGE_MS &&
                !failedStatus;
        }
        if (!autoPrintEligibleRef.current) return;
        // QRIS gateway masih menunggu: jangan konsumsi flag, cetak setelah lunas.
        if (showQris) return;

        const storageKey = autoPrintStorageKey(transaction.id);
        try {
            if (window.sessionStorage.getItem(storageKey)) {
                autoPrintedForRef.current = transaction.id;
                return;
            }
            // Tandai SEBELUM mencoba: sekali pakai, reload tidak memicu lagi
            // walau Bluetooth gagal (user bisa klik tombol Bluetooth manual).
            window.sessionStorage.setItem(storageKey, "1");
        } catch {
            // sessionStorage tidak tersedia: ref di bawah tetap mencegah dobel
            // selama halaman ini hidup.
        }
        autoPrintedForRef.current = transaction.id;
        if (!canPrintBluetooth) {
            toast.error("Cetak otomatis Bluetooth gagal: akun ini tidak punya permission cetak Bluetooth.");
            return;
        }
        (async () => {
            try {
                const paperSize = printerSettings.paperSize || "80mm";
                const data = await withLogoRaster(paperSize);
                await printViaBluetooth(
                    buildReceiptBytes(data, paperSize)
                );
                toast.success("Struk tercetak otomatis via Bluetooth.");
                await kickDrawerBluetooth();
            } catch (error) {
                toast.error(
                    `Cetak otomatis via Bluetooth gagal: ${error.message || "printer Bluetooth belum terhubung."} Transaksi tetap tersimpan.`
                );
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [transaction?.id, printerSettings?.autoPrint, receiptData, showQris]);

    // Kirim manual struk 58mm ke WhatsApp pelanggan (pengganti tombol
    // Share lama). Endpoint JSON via axios; hasil sukses/gagal tampil
    // di modal dan tercatat di log pengiriman.
    const handleOpenWhatsapp = () => {
        // no_telp tersimpan sebagai angka (bigInteger) dan datang
        // sebagai number JSON; state modal harus selalu string agar
        // tidak terkirim sebagai angka dan ditolak validasi server.
        const stored = transaction.customer?.no_telp;
        setWhatsappTarget(stored === null || stored === undefined ? "" : String(stored));
        setWhatsappResult(null);
        setShowWhatsappModal(true);
    };

    const handleSendWhatsapp = async () => {
        setWhatsappSending(true);
        setWhatsappResult(null);
        try {
            const res = await httpPost(
                route("transactions.send-whatsapp-receipt", transaction.invoice),
                { target: whatsappTarget ? String(whatsappTarget) : null }
            );
            setWhatsappResult(res.data);
            if (res.data.status) {
                toast.success(res.data.message);
            } else {
                toast.error(res.data.message);
            }
        } catch (e) {
            const message = e?.data?.message || e?.message || "Gagal mengirim struk WhatsApp";
            setWhatsappResult({ status: false, message });
            toast.error(message);
        } finally {
            setWhatsappSending(false);
        }
    };

    const handleConfirmPayment = () => {
        setShowConfirmModal(false);
        confirmWithPassword(
            (password, makeCallbacks) => {
                setIsConfirming(true);
                router.patch(
                    route("transactions.confirm-payment", transaction.id),
                    { current_password: password },
                    makeCallbacks({
                        onFinish: () => setIsConfirming(false),
                    })
                );
            },
            {
                description:
                    "Masukkan password akun Anda untuk mengonfirmasi pembayaran transfer ini.",
                confirmLabel: "Konfirmasi Pembayaran",
            }
        );
    };

    return (
        <>
            <Head title="Invoice Penjualan" />

            <div className="min-h-screen bg-slate-100 dark:bg-slate-950 py-8 px-4 print:bg-white print:p-0">
                <div className="max-w-4xl mx-auto space-y-6">
                    <PrintToolbar
                        transaction={transaction}
                        printMode={printMode}
                        setPrintMode={setPrintMode}
                        onBluetoothPrint={canPrintBluetooth ? handleBluetoothPrint : null}
                        bluetoothPrinting={bluetoothPrinting}
                        showPaymentLink={showPaymentLink}
                        showQris={showQris}
                        canDownloadQris={canDownloadQris}
                        bluetoothPaperSize={printerSettings?.paperSize || "80mm"}
                        canConfirmPayment={canConfirmPayment}
                        paymentMethodKey={paymentMethodKey}
                        paymentStatusKey={paymentStatusKey}
                        onOpenConfirm={() => setShowConfirmModal(true)}
                        onSendWhatsapp={handleOpenWhatsapp}
                        whatsappSending={whatsappSending}
                    />

                    {(printMode === "thermal80" || printMode === "thermal58") && (
                        <div className="flex justify-center print:block">
                            <div className="bg-white rounded-2xl border border-slate-200 dark:border-slate-700 shadow-xl p-4 print:shadow-none print:border-0 print:p-0 print:rounded-none">
                                {printMode === "thermal80" ? (
                                    <ThermalReceipt
                                        transaction={transaction}
                                        storeName={storeHeader.name}
                                        storeAddress={storeHeader.address}
                                        storePhone={storeHeader.phone}
                                        storeEmail={storeHeader.email}
                                        storeWebsite={storeHeader.website}
                                        storeLogo={storeHeader.logo}
                                        receiptSettings={receiptSettings}
                                    />
                                ) : (
                                    <ThermalReceipt58mm
                                        transaction={transaction}
                                        storeName={storeHeader.name}
                                        storeAddress={storeHeader.address}
                                        storePhone={storeHeader.phone}
                                        storeEmail={storeHeader.email}
                                        storeWebsite={storeHeader.website}
                                        storeLogo={storeHeader.logo}
                                        receiptSettings={receiptSettings}
                                    />
                                )}
                            </div>
                        </div>
                    )}

                    {printMode === "shipping" && (
                        <div className="flex justify-center items-center py-10 print:py-0 print:block">
                            <div className="w-full max-w-[150mm] mx-auto transition-all duration-300 transform scale-100 md:scale-110 lg:scale-125 print:scale-100">
                                <ShippingLabel
                                    transaction={transaction}
                                    store={store}
                                    timezone={timezone}
                                />
                            </div>
                        </div>
                    )}

                    {printMode === "invoice" && (
                        <PrintInvoiceView
                            transaction={transaction}
                            store={store}
                            items={items}
                            baseSubtotal={baseSubtotal}
                            promoDiscountTotal={promoDiscountTotal}
                            paymentStatusColor={paymentStatusColor}
                            paymentStatusLabel={paymentStatusLabel}
                            paymentMethodLabel={paymentMethodLabel}
                            paymentMethodKey={paymentMethodKey}
                            tenderLabels={TENDER_LABELS}
                            timezone={timezone}
                        />
                    )}
                </div>
            </div>

            {showConfirmModal && canConfirmPayment && (
                <PrintPaymentModal
                    open={showConfirmModal}
                    transaction={transaction}
                    isConfirming={isConfirming}
                    onClose={() => setShowConfirmModal(false)}
                    onConfirm={handleConfirmPayment}
                />
            )}
            <SendWhatsappReceiptModal
                open={showWhatsappModal}
                transaction={transaction}
                target={whatsappTarget}
                setTarget={setWhatsappTarget}
                isSending={whatsappSending}
                result={whatsappResult}
                onClose={() => setShowWhatsappModal(false)}
                onSend={handleSendWhatsapp}
            />
            {passwordConfirmDialog}
        </>
    );
}