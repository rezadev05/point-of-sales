import { useState } from "react";
import { useTranslation } from "react-i18next";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, useForm, usePage } from "@inertiajs/react";
import Input from "@/Components/UI/Input";
import ThermalReceipt, { ThermalReceipt58mm } from "@/Components/Receipt/ThermalReceipt";
import { useAuthorization } from "@/Utils/authorization";
import toast from "react-hot-toast";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import PageHeader from "@/Components/UI/PageHeader";
import Select from "@/Components/UI/Select";
import Switch from "@/Components/UI/Switch";
import {
    requestPrinter,
    disconnectPrinter,
    printReceipt,
    kickDrawer,
} from "@/Utils/escpos";

export default function Printer({ settings }) {
    const { t } = useTranslation();
    const { receiptSettings } = usePage().props;
    const outlet = receiptSettings?.outlet || {};
    const { can } = useAuthorization();
    const canUpdateReceipt = can("receipt-update");
    const { data, setData, post, processing, errors } = useForm({
        printer_auto_print: settings.printer_auto_print || false,
        printer_paper_size: settings.printer_paper_size || "80mm",
        receipt_footer_text: settings.receipt_footer_text || "",
        receipt_show_logo: settings.receipt_show_logo ?? true,
        receipt_show_outlet_name: settings.receipt_show_outlet_name ?? true,
        receipt_show_outlet_address: settings.receipt_show_outlet_address ?? true,
        receipt_show_outlet_phone: settings.receipt_show_outlet_phone ?? true,
        receipt_show_outlet_email: settings.receipt_show_outlet_email ?? true,
        receipt_show_outlet_website: settings.receipt_show_outlet_website ?? true,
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
        footerText: data.receipt_footer_text,
        showLogo: data.receipt_show_logo,
        showOutletName: data.receipt_show_outlet_name,
        showOutletAddress: data.receipt_show_outlet_address,
        showOutletPhone: data.receipt_show_outlet_phone,
        showOutletEmail: data.receipt_show_outlet_email,
        showOutletWebsite: data.receipt_show_outlet_website,
        showBarcode: data.receipt_show_barcode,
    };
    const [printerConnected, setPrinterConnected] = useState(false);
    const [printerBusy, setPrinterBusy] = useState(false);

    const handleConnect = async () => {
        setPrinterBusy(true);
        try {
            await requestPrinter();
            setPrinterConnected(true);
            toast.success("Printer terhubung");
        } catch (e) {
            toast.error(e.message || "Gagal menghubungkan printer");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleTestPrint = async () => {
        setPrinterBusy(true);
        try {
            await printReceipt(
                {
                    store_name: "TEST PRINT",
                    invoice: "TEST-001",
                    created_at: new Date().toLocaleString("id-ID"),
                    items: [{ qty: 1, name: "Produk Uji Cetak", price: 1000 }],
                    money: (v) => `Rp${Number(v || 0).toLocaleString("id-ID")}`,
                    subtotal: 1000,
                    discount_total: 0,
                    tax_total: 0,
                    shipping_cost: 0,
                    grand_total: 1000,
                    payment_method_label: "Tunai",
                    cash_received: 1000,
                    change: 0,
                },
                data.printer_paper_size
            );
            toast.success("Test print terkirim");
        } catch (e) {
            toast.error(e.message || "Gagal test print");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleKickDrawer = async () => {
        setPrinterBusy(true);
        try {
            await kickDrawer();
            toast.success("Drawer dikick");
        } catch (e) {
            toast.error(e.message || "Gagal kick drawer");
        } finally {
            setPrinterBusy(false);
        }
    };

    const handleDisconnect = async () => {
        await disconnectPrinter();
        setPrinterConnected(false);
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
                />

                <form onSubmit={submit} className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 space-y-6 max-w-lg">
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

                    <div className="space-y-4 border-t border-slate-100 dark:border-slate-800 pt-4">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300">
                            Tampilan Struk (58mm &amp; 80mm sama, beda ukuran)
                        </h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400">
                            Header struk diambil dari data outlet (logo, nama, alamat, telepon, email, website/sosmed). Atur tampilannya di bawah ini, datanya di menu Outlet.
                        </p>
                        <Field label="Teks Footer Struk" error={errors.receipt_footer_text}>
                            <Input
                                value={data.receipt_footer_text}
                                onChange={(e) => setData("receipt_footer_text", e.target.value)}
                                placeholder="mis. Terima kasih sudah belanja"
                                disabled={!canUpdateReceipt}
                            />
                        </Field>
                        {[
                            ["receipt_show_logo", "Tampilkan logo outlet"],
                            ["receipt_show_outlet_name", "Tampilkan nama outlet"],
                            ["receipt_show_outlet_address", "Tampilkan alamat outlet"],
                            ["receipt_show_outlet_phone", "Tampilkan nomor telepon outlet"],
                            ["receipt_show_outlet_email", "Tampilkan email outlet"],
                            ["receipt_show_outlet_website", "Tampilkan website/sosmed outlet"],
                            ["receipt_show_barcode", "Tampilkan barcode di bagian bawah"],
                        ].map(([key, label]) => (
                            <Switch
                                key={key}
                                checked={data[key]}
                                onChange={(e) => setData(key, e.target.checked)}
                                disabled={!canUpdateReceipt}
                                label={label}
                            />
                        ))}
                        {!canUpdateReceipt && (
                            <p className="text-xs text-amber-600 dark:text-amber-400">
                                Perubahan tampilan struk memerlukan permission receipt-update.
                            </p>
                        )}
                    </div>

                    <Switch
                        checked={data.printer_auto_print}
                        onChange={(e) => setData("printer_auto_print", e.target.checked)}
                        label="Cetak otomatis setelah transaksi"
                    />

                    <div className="pt-4 border-t border-slate-100 dark:border-slate-800 space-y-3">
                        <p className="text-sm text-slate-500">Printer thermal terhubung via WebUSB (Chrome/Edge)</p>
                        <div className="flex flex-wrap gap-2">
                            {!printerConnected ? (
                                <Button
                                    variant="secondary"
                                    onClick={handleConnect}
                                    disabled={printerBusy}
                                    className="text-primary-600"
                                >
                                    Hubungkan Printer
                                </Button>
                            ) : (
                                <>
                                    <Button
                                        variant="secondary"
                                        onClick={handleTestPrint}
                                        disabled={printerBusy}
                                        className="text-primary-600"
                                    >
                                        Test Print
                                    </Button>
                                    <Button
                                        variant="secondary"
                                        onClick={handleKickDrawer}
                                        disabled={printerBusy}
                                    >
                                        Buka Laci (Kick)
                                    </Button>
                                    <Button
                                        variant="secondary"
                                        onClick={handleDisconnect}
                                        className="text-danger-600"
                                    >
                                        Putuskan
                                    </Button>
                                </>
                            )}
                        </div>
                        <Button type="submit" disabled={processing} loading={processing}>
                            {processing ? t("common.buttons.saving") : "Simpan Pengaturan"}
                        </Button>
                    </div>
                </form>

                <div className="flex flex-wrap gap-6 items-start">
                    <div>
                        <p className="text-sm font-medium mb-2">Preview 80mm</p>
                        <div className="bg-white border border-slate-200 rounded-xl p-2">
                            <ThermalReceipt transaction={previewTransaction} storeName={outlet.name} storeAddress={outlet.address} storePhone={outlet.phone} storeEmail={outlet.email} storeWebsite={outlet.website} storeLogo={outlet.logo} receiptSettings={previewReceiptSettings} />
                        </div>
                    </div>
                    <div>
                        <p className="text-sm font-medium mb-2">Preview 58mm</p>
                        <div className="bg-white border border-slate-200 rounded-xl p-2">
                            <ThermalReceipt58mm transaction={previewTransaction} storeName={outlet.name} storeAddress={outlet.address} storePhone={outlet.phone} storeEmail={outlet.email} storeWebsite={outlet.website} storeLogo={outlet.logo} receiptSettings={previewReceiptSettings} />
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}

Printer.layout = (page) => <DashboardLayout children={page} />;