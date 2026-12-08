import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import { useState, useEffect } from "react";
import toast from "react-hot-toast";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import Switch from "@/Components/UI/Switch";
import { get, post as httpPost } from "@/Services/http";
import { IconPlugConnected, IconPlugConnectedX } from "@tabler/icons-react";

export default function Whatsapp({ settings, waStatus, canViewReceiptLogs = false }) {
    const { data, setData, post, processing } = useForm({
        wa_service_url: settings.wa_service_url || "",
        wa_enabled: settings.wa_enabled || false,
        wa_auto_reminder: settings.wa_auto_reminder || false,
        wa_auto_receipt: settings.wa_auto_receipt || false,
    });

    const [status, setStatus] = useState(waStatus || { connected: false, phone: null, qr: null, starting: false });
    const [polling, setPolling] = useState(false);
    const [actionProcessing, setActionProcessing] = useState(false);
    const [testNumber, setTestNumber] = useState("");

    const urlChanged = (data.wa_service_url || "") !== (settings.wa_service_url || "");

    useEffect(() => {
        let interval;
        if (polling || status.starting) {
            interval = setInterval(() => {
                fetchStatus();
            }, 3000);
        }
        return () => clearInterval(interval);
    }, [polling, status.starting]);

    const fetchStatus = async () => {
        try {
            const res = await get(route("settings.whatsapp.status"));
            setStatus(res.data);
            if (res.data.connected || (res.data.error && !res.data.starting)) setPolling(false);
        } catch {
            return;
        }
    };

    // Connect/disconnect/test are JSON endpoints: they must go through axios,
    // not an Inertia visit, otherwise Inertia rejects the plain JSON response.
    const handleConnect = async () => {
        if (urlChanged) {
            toast.error("Simpan pengaturan dulu agar alamat service yang baru dipakai.");
            return;
        }
        setActionProcessing(true);
        try {
            const res = await httpPost(route("settings.whatsapp.start"));
            if (res.data.status) {
                setStatus((s) => ({ ...s, starting: true, error: null }));
                setPolling(true);
                toast.success(res.data.message || "Menghubungkan WhatsApp...");
                fetchStatus();
            } else {
                setStatus((s) => ({ ...s, starting: false, error: res.data.message }));
                toast.error(res.data.message || "Gagal menghubungkan");
            }
        } catch (e) {
            const message = e?.data?.message || e?.message || "Gagal menghubungkan";
            setStatus((s) => ({ ...s, starting: false, error: message }));
            toast.error(message);
        } finally {
            setActionProcessing(false);
        }
    };

    const handleDisconnect = async () => {
        setActionProcessing(true);
        try {
            const res = await httpPost(route("settings.whatsapp.disconnect"));
            if (res.data.status) {
                setStatus({ connected: false, phone: null, qr: null, starting: false, error: null });
                toast.success(res.data.message || "Koneksi diputuskan");
            } else {
                toast.error(res.data.message || "Gagal memutuskan koneksi");
            }
        } catch (e) {
            toast.error(e?.data?.message || e?.message || "Gagal memutuskan koneksi");
        } finally {
            setActionProcessing(false);
        }
    };

    const handleSave = (e) => {
        e.preventDefault();
        post(route("settings.whatsapp.update"), {
            preserveScroll: true,
            onSuccess: () => toast.success("Pengaturan WhatsApp disimpan"),
            onError: () => toast.error("Gagal menyimpan"),
        });
    };

    const handleTest = async () => {
        if (!testNumber) return toast.error("Masukkan nomor tujuan");
        setActionProcessing(true);
        try {
            const res = await httpPost(route("settings.whatsapp.test"), { target: testNumber });
            if (res.data.status) {
                toast.success("Pesan test terkirim!");
            } else {
                toast.error(res.data.message || "Gagal mengirim");
            }
        } catch (e) {
            toast.error(e?.data?.message || e?.message || "Gagal mengirim");
        } finally {
            setActionProcessing(false);
        }
    };

    return (
        <>
            <Head title="Pengaturan WhatsApp" />
            <div className="space-y-6">
                <PageHeader
                    title="WhatsApp Gateway"
                    description="Hubungkan WhatsApp untuk kirim pesan otomatis via campaign CRM"
                />

                {canViewReceiptLogs && (
                    <div>
                        <Link
                            href={route("settings.whatsapp.logs")}
                            className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
                        >
                            Log Pengiriman Struk WhatsApp
                        </Link>
                    </div>
                )}

                {/* Status Card */}
                <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 max-w-lg">
                    <div className="flex items-center gap-3 mb-4">
                        <div className={`w-3 h-3 rounded-full ${status.connected ? "bg-emerald-500" : status.starting ? "bg-amber-400 animate-pulse" : "bg-slate-300"}`} />
                        <span className="font-medium text-slate-800 dark:text-white">
                            {status.connected
                                ? `Terhubung (${status.phone})`
                                : status.starting
                                    ? "Menghubungkan..."
                                    : "Terputus"}
                        </span>
                    </div>

                    {status.error && !status.connected && (
                        <div className="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-300">
                            {status.error}
                        </div>
                    )}

                    {status.qr && !status.connected && (
                        <div className="mb-4 text-center">
                            <img src={status.qr} alt="QR Code" className="mx-auto w-48 h-48" />
                            <p className="text-xs text-slate-400 mt-2">
                                Scan dengan WhatsApp &gt; Perangkat Tertaut &gt; Perangkat Baru
                            </p>
                        </div>
                    )}

                    {!status.connected && (
                        <Button onClick={handleConnect} disabled={actionProcessing || status.starting}>
                            <IconPlugConnected size={18} />
                            {status.starting ? "Menghubungkan..." : "Hubungkan WhatsApp"}
                        </Button>
                    )}
                    {status.connected && (
                        <Button variant="danger" onClick={handleDisconnect} disabled={actionProcessing}>
                            <IconPlugConnectedX size={18} />
                            Putuskan Koneksi
                        </Button>
                    )}
                </div>

                {/* Settings Form */}
                <form onSubmit={handleSave} className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 space-y-6 max-w-lg">
                    <Field
                        label="URL Service WhatsApp"
                        hint="Alamat Node.js service whatsapp-web.js. Default http://127.0.0.1:3001. WA_SERVICE_TOKEN di .env POS harus sama dengan token di whatsapp-service."
                    >
                        <Input
                            type="text"
                            value={data.wa_service_url}
                            onChange={(e) => setData("wa_service_url", e.target.value)}
                            className="h-11"
                            placeholder="http://127.0.0.1:3001"
                        />
                    </Field>

                    <Switch
                        checked={data.wa_enabled}
                        onChange={(e) => setData("wa_enabled", e.target.checked)}
                        label="Aktifkan WhatsApp Gateway"
                    />

                    <div className="border-t border-slate-100 dark:border-slate-800 pt-4">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">Kirim Otomatis</h3>
                        <div className="space-y-2">
                            <Switch
                                checked={data.wa_auto_reminder}
                                onChange={(e) => setData("wa_auto_reminder", e.target.checked)}
                                label="Kirim reminder piutang otomatis"
                            />
                            <Switch
                                checked={data.wa_auto_receipt}
                                onChange={(e) => setData("wa_auto_receipt", e.target.checked)}
                                label="Kirim struk otomatis ke WhatsApp"
                            />
                            <p className="text-xs text-slate-400">
                                Struk 58mm dikirim ke nomor WhatsApp pelanggan setiap
                                transaksi berhasil/lunas. Hasil kirim tercatat di log
                                pengiriman.
                            </p>
                        </div>
                    </div>

                    <div className="flex justify-end pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="submit" disabled={processing} loading={processing}>
                            Simpan Pengaturan
                        </Button>
                    </div>
                </form>

                {/* Test Send */}
                {status.connected && (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 max-w-lg">
                        <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">Test Kirim Pesan</h3>
                        <div className="flex items-end gap-2">
                            <Field label="Nomor Tujuan" className="flex-1">
                                <Input
                                    type="text"
                                    value={testNumber}
                                    onChange={(e) => setTestNumber(e.target.value)}
                                    placeholder="0812xxxxxxx"
                                    className="h-11"
                                />
                            </Field>
                            <Button onClick={handleTest} disabled={actionProcessing}>
                                Kirim
                            </Button>
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

Whatsapp.layout = (page) => <DashboardLayout children={page} />;