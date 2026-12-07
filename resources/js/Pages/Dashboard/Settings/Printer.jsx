import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, useForm, usePage } from "@inertiajs/react";
import Textarea from "@/Components/UI/Textarea";
import ThermalReceipt, { ThermalReceipt58mm } from "@/Components/Receipt/ThermalReceipt";
import { useAuthorization } from "@/Utils/authorization";
import { IconCashRegister, IconPrinter } from "@tabler/icons-react";
import toast from "react-hot-toast";
import Button, { IconButton } from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import PageHeader from "@/Components/UI/PageHeader";
import Select from "@/Components/UI/Select";
import Switch from "@/Components/UI/Switch";
import { buildReceiptBytes, drawerKickBytes, rasterizeLogoImage } from "@/Utils/escpos";
import {
    connectBluetoothPrinter,
    detectBluetoothPrinterConnection,
    disconnectBluetoothPrinter,
    isBluetoothPrinterConnected,
    onBluetoothPrinterDisconnect,
    printViaBluetooth,
} from "@/Utils/bluetoothPrinter";

// Jeda sebelum satu kali percobaan sambung ulang saat printer putus
// sendiri (bukan oleh pengguna). Satu kali saja — bila gagal, status
// tetap Disconnect sampai pengguna menekan Connect.
const AUTO_RECONNECT_DELAY_MS = 1500;

export default function Printer({ settings }) {
    const { t } = useTranslation();
    const { receiptSettings } = usePage().props;
    // Header preview/test print dari OUTLET; logo dari Profil Toko.
    const store = receiptSettings?.store || {};
    const { can } = useAuthorization();
    const canUpdateReceipt = can("receipt-update");
    const { data, setData, post, processing, errors } = useForm({
        printer_auto_print: settings.printer_auto_print || false,
        printer_paper_size: settings.printer_paper_size || "80mm",
        receipt_footer_text: settings.receipt_footer_text || "",
        receipt_show_logo: settings.receipt_show_logo ?? true,
        receipt_show_store_name: settings.receipt_show_store_name ?? true,
        receipt_show_store_address: settings.receipt_show_store_address ?? true,
        receipt_show_store_phone: settings.receipt_show_store_phone ?? true,
        receipt_show_store_email: settings.receipt_show_store_email ?? true,
        receipt_show_store_website: settings.receipt_show_store_website ?? true,
        receipt_show_barcode: settings.receipt_show_barcode ?? true,
    });
    const previewTransaction = {
        invoice: "TRX-CONTOH",
        created_at: new Date().toISOString(),
        cashier: { name: "Kasir" },
        customer: { name: "Umum" },
        details: [{ id: 1, qty: 1, price: 15000, unit_price: 15000, product: { title: "Produk Contoh" } }],
        grand_total: 15000,
        cash: 15000,
        change: 0,
        payment_method: "cash",
    };
    const previewReceiptSettings = {
        timezone: receiptSettings?.timezone || "Asia/Jakarta",
        footerText: data.receipt_footer_text,
        showLogo: data.receipt_show_logo,
        showStoreName: data.receipt_show_store_name,
        showStoreAddress: data.receipt_show_store_address,
        showStorePhone: data.receipt_show_store_phone,
        showStoreEmail: data.receipt_show_store_email,
        showStoreWebsite: data.receipt_show_store_website,
        showBarcode: data.receipt_show_barcode,
    };
    // Hanya dua status: "connected" atau "disconnected". Status awal
    // dibaca dari koneksi yang masih hidup di sesi halaman ini (SPA
    // tanpa refresh); bila belum terhubung, halaman mencoba sambung
    // otomatis ke printer yang sudah pernah diizinkan (lihat useEffect
    // di bawah) — kecuali pengguna sudah menekan Disconnect dalam
    // sesi halaman ini.
    const [printerStatus, setPrinterStatus] = useState(() =>
        isBluetoothPrinterConnected() ? "connected" : "disconnected",
    );
    const [printerBusy, setPrinterBusy] = useState(false);
    const isConnected = printerStatus === "connected";
    // Penanda "pengguna sudah menekan Disconnect setelah halaman ini
    // dibuka/di-refresh". Hidup di memori halaman saja, jadi reset
    // saat refresh — pemutusan sebelum refresh tidak lagi menghalangi
    // percobaan sambung otomatis pada pemuatan baru.
    const userDisconnectedRef = useRef(false);
    // Percobaan ulang saat putus tak terduga hanya sekali per kejadian
    // putus; direset setiap kali koneksi berhasil (otomatis/manual).
    const retryUsedRef = useRef(false);
    const retryTimerRef = useRef(null);

    const clearRetryTimer = () => {
        if (retryTimerRef.current) {
            clearTimeout(retryTimerRef.current);
            retryTimerRef.current = null;
        }
    };

    // Saat halaman dibuka/di-refresh, sistem wajib mencoba connect
    // kembali ke printer yang sudah pernah diizinkan — kecuali
    // pengguna sudah menekan Disconnect dalam sesi halaman ini.
    // Bila printer putus sendiri (bukan oleh pengguna), sistem
    // mencoba sambung ulang SATU kali setelah jeda singkat; bila
    // gagal, status tetap Disconnect sampai pengguna menekan Connect.
    useEffect(() => {
        let active = true;

        // Mencoba menyambung tanpa chooser ke printer yang sudah
        // pernah diizinkan. Tidak pernah jalan bila pengguna sudah
        // menekan Disconnect dalam sesi halaman ini.
        const tryAutoConnect = async () => {
            if (!active || userDisconnectedRef.current) return false;
            if (isBluetoothPrinterConnected()) {
                if (active) setPrinterStatus("connected");
                return true;
            }
            let connected = false;
            try {
                connected = await detectBluetoothPrinterConnection();
            } catch {
                connected = false;
            }
            if (active && connected && !userDisconnectedRef.current) {
                retryUsedRef.current = false;
                setPrinterStatus("connected");
                return true;
            }
            return false;
        };

        if (isBluetoothPrinterConnected()) {
            setPrinterStatus("connected");
        } else {
            tryAutoConnect();
        }

        const stopListening = onBluetoothPrinterDisconnect(() => {
            if (!active) return;
            setPrinterStatus("disconnected");
            // Putus tak terduga (bukan oleh pengguna): coba sambung
            // ulang SATU kali setelah jeda singkat. Bila pengguna
            // yang menekan Disconnect, penanda aktif dan tidak ada
            // percobaan sama sekali.
            if (userDisconnectedRef.current || retryUsedRef.current) return;
            retryUsedRef.current = true;
            retryTimerRef.current = setTimeout(() => {
                retryTimerRef.current = null;
                tryAutoConnect();
            }, AUTO_RECONNECT_DELAY_MS);
        });

        return () => {
            active = false;
            clearRetryTimer();
            stopListening();
        };
    }, []);

    const handleConnect = async () => {
        // Pengguna menghubungkan lagi: penanda putus dihapus, jadi
        // percobaan otomatis berikutnya (mis. putus tak terduga)
        // boleh jalan lagi.
        userDisconnectedRef.current = false;
        retryUsedRef.current = false;
        clearRetryTimer();
        setPrinterBusy(true);
        try {
            await connectBluetoothPrinter();
            setPrinterStatus("connected");
            toast.success("Printer Bluetooth terhubung");
        } catch (e) {
            toast.error(e.message || "Gagal menghubungkan printer Bluetooth");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleTestPrint = async () => {
        setPrinterBusy(true);
        try {
            // Logo raster disiapkan async; gagal load -> test print tetap
            // jalan tanpa logo (bukan error).
            let logoRaster = null;
            if (data.receipt_show_logo && store.logo) {
                logoRaster = await rasterizeLogoImage(store.logo, data.printer_paper_size);
            }
            await printViaBluetooth(
                buildReceiptBytes(
                    {
                        store_name: store.name || "Dikasir",
                        store_address: store.address || "",
                        store_phone: store.phone || "",
                        store_email: store.email || "",
                        store_website: store.website || "",
                        show_store_name: data.receipt_show_store_name,
                        show_store_address: data.receipt_show_store_address,
                        show_store_phone: data.receipt_show_store_phone,
                        show_store_email: data.receipt_show_store_email,
                        show_store_website: data.receipt_show_store_website,
                        show_barcode: data.receipt_show_barcode,
                        show_logo: data.receipt_show_logo,
                        logo_raster: logoRaster,
                        invoice: previewTransaction.invoice,
                        created_at: new Date().toLocaleString("id-ID", {
                            timeZone: receiptSettings?.timezone || "Asia/Jakarta",
                        }),
                        cashier: previewTransaction.cashier.name,
                        customer_name: previewTransaction.customer.name,
                        items: previewTransaction.details.map((item) => ({
                            qty: item.qty,
                            name: item.product.title,
                            price: item.price,
                            unit_price: item.unit_price,
                        })),
                        money: (v) => `Rp${Number(v || 0).toLocaleString("id-ID")}`,
                        subtotal: previewTransaction.grand_total,
                        discount_total: 0,
                        tax_total: 0,
                        shipping_cost: 0,
                        grand_total: previewTransaction.grand_total,
                        payment_method_label: "TUNAI",
                        cash_received: previewTransaction.cash,
                        change: previewTransaction.change,
                        footer: data.receipt_footer_text || "Terima kasih!",
                    },
                    data.printer_paper_size
                )
            );
            setPrinterStatus("connected");
            toast.success("Test print Bluetooth terkirim");
        } catch (e) {
            toast.error(e.message || "Gagal test print Bluetooth");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleKickDrawer = async () => {
        setPrinterBusy(true);
        try {
            await printViaBluetooth(drawerKickBytes());
            toast.success("Drawer dikick");
        } catch (e) {
            toast.error(e.message || "Gagal kick drawer");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleDisconnect = async () => {
        // Pengguna yang memutuskan: tandai agar tidak ada percobaan
        // sambung otomatis apa pun selama halaman ini masih dibuka.
        userDisconnectedRef.current = true;
        clearRetryTimer();
        await disconnectBluetoothPrinter();
        setPrinterStatus("disconnected");
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("settings.printer.update"), {
            preserveScroll: true,
            onSuccess: () => toast.success("Pengaturan printer disimpan"),
            onError: () => toast.error("Gagal menyimpan"),
        });
    };

    return (
        <>
            <Head title="Pengaturan Printer" />
            <div className="space-y-6">
                <PageHeader
                    title="Pengaturan Printer"
                    description="Atur printer thermal untuk cetak struk otomatis"
                    actions={
                        <span
                            role="status"
                            className="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                        >
                            <span
                                aria-hidden="true"
                                className={`h-2.5 w-2.5 rounded-full ${isConnected ? "bg-emerald-500" : "bg-rose-500"}`}
                            />
                            {isConnected ? "Connect" : "Disconnect"}
                        </span>
                    }
                />

                <form onSubmit={submit} className="w-full bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 space-y-6">
                    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2">
                        <Field label="Ukuran Kertas" error={errors.printer_paper_size}>
                            <Select
                                value={data.printer_paper_size}
                                onChange={(e) => setData("printer_paper_size", e.target.value)}
                                className="h-11"
                            >
                                <option value="80mm">80 mm</option>
                                <option value="58mm">58 mm</option>
                            </Select>
                        </Field>
                        <Switch
                            checked={data.printer_auto_print}
                            onChange={(e) => setData("printer_auto_print", e.target.checked)}
                            label="Cetak otomatis via Bluetooth setelah transaksi"
                            className="flex h-11 w-full items-center rounded-xl border border-slate-200 px-4 dark:border-slate-800"
                        />
                    </div>

                    <div className="space-y-4 border-t border-slate-100 dark:border-slate-800 pt-4">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300">
                            Tampilan Struk (58mm &amp; 80mm sama, beda ukuran)
                        </h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400">
                            Header struk (logo, nama, alamat, telepon, email, website/sosmed) diambil dari Profil Toko. Atur tampilannya di bawah ini, datanya di menu Profil Toko.
                        </p>
                        <Field label="Teks Footer Struk" error={errors.receipt_footer_text}>
                            <Textarea
                                rows={3}
                                value={data.receipt_footer_text}
                                onChange={(e) => setData("receipt_footer_text", e.target.value)}
                                placeholder={"mis. Terima kasih sudah belanja\nSampai jumpa lagi"}
                                disabled={!canUpdateReceipt}
                            />
                        </Field>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            {[
                                ["receipt_show_logo", "Tampilkan logo toko"],
                                ["receipt_show_store_name", "Tampilkan nama toko"],
                                ["receipt_show_store_address", "Tampilkan alamat toko"],
                                ["receipt_show_store_phone", "Tampilkan nomor telepon toko"],
                                ["receipt_show_store_email", "Tampilkan email toko"],
                                ["receipt_show_store_website", "Tampilkan website/sosmed toko"],
                                ["receipt_show_barcode", "Tampilkan barcode di bagian bawah"],
                            ].map(([key, label]) => (
                                <Switch
                                    key={key}
                                    checked={data[key]}
                                    onChange={(e) => setData(key, e.target.checked)}
                                    disabled={!canUpdateReceipt}
                                    label={label}
                                    className="flex w-full items-center rounded-xl border border-slate-200 px-4 py-3 dark:border-slate-800"
                                />
                            ))}
                        </div>
                        {!canUpdateReceipt && (
                            <p className="text-xs text-amber-600 dark:text-amber-400">
                                Perubahan tampilan struk memerlukan permission receipt-update.
                            </p>
                        )}
                    </div>

                    <div className="pt-4 border-t border-slate-100 dark:border-slate-800 space-y-3">
                        <p className="text-sm text-slate-500">Printer thermal terhubung via Bluetooth (Chrome/Edge). Pasangkan printer di pengaturan perangkat dulu, lalu hubungkan di sini.</p>
                        <div className="flex flex-wrap items-center gap-2">
                            {isConnected ? (
                                <Button
                                    variant="secondary"
                                    onClick={handleDisconnect}
                                    disabled={printerBusy}
                                    className="h-10 text-danger-600"
                                >
                                    Disconnect
                                </Button>
                            ) : (
                                <Button
                                    variant="secondary"
                                    onClick={handleConnect}
                                    disabled={printerBusy}
                                    className="h-10 text-primary-600"
                                >
                                    Connect
                                </Button>
                            )}
                            <IconButton
                                variant="secondary"
                                label="Test Print"
                                title="Test Print"
                                onClick={handleTestPrint}
                                disabled={!isConnected || printerBusy}
                                className="text-primary-600"
                            >
                                <IconPrinter size={18} />
                            </IconButton>
                            <IconButton
                                variant="secondary"
                                label="Buka Laci"
                                title="Buka Laci"
                                onClick={handleKickDrawer}
                                disabled={!isConnected || printerBusy}
                            >
                                <IconCashRegister size={18} />
                            </IconButton>
                            <Button
                                type="submit"
                                disabled={processing}
                                loading={processing}
                                className="h-10 sm:ml-auto"
                            >
                                {processing ? t("common.buttons.saving") : "Simpan Pengaturan"}
                            </Button>
                        </div>
                    </div>
                </form>

                <div className="flex flex-wrap gap-6 items-start">
                    <div>
                        <p className="text-sm font-medium mb-2">Preview 80mm</p>
                        <div className="bg-white border border-slate-200 rounded-xl p-2">
                            <ThermalReceipt transaction={previewTransaction} storeName={store.name} storeAddress={store.address} storePhone={store.phone} storeEmail={store.email} storeWebsite={store.website} storeLogo={store.logo} receiptSettings={previewReceiptSettings} />
                        </div>
                    </div>
                    <div>
                        <p className="text-sm font-medium mb-2">Preview 58mm</p>
                        <div className="bg-white border border-slate-200 rounded-xl p-2">
                            <ThermalReceipt58mm transaction={previewTransaction} storeName={store.name} storeAddress={store.address} storePhone={store.phone} storeEmail={store.email} storeWebsite={store.website} storeLogo={store.logo} receiptSettings={previewReceiptSettings} />
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}

Printer.layout = (page) => <DashboardLayout children={page} />;