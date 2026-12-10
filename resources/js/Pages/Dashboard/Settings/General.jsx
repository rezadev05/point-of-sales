import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";
import toast from "react-hot-toast";
import {
    IconArrowDown,
    IconArrowUp,
    IconClock,
    IconDeviceFloppy,
    IconHash,
    IconPhoto,
    IconPlus,
    IconTrash,
    IconWallet,
    IconTruckDelivery,
} from "@tabler/icons-react";
import Button, { IconButton } from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import Select from "@/Components/UI/Select";
import Switch from "@/Components/UI/Switch";

const formatRupiah = (amount) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        maximumFractionDigits: 0,
    }).format(amount || 0);

const INDONESIA_TIMEZONES = [
    "Asia/Jakarta",
    "Asia/Pontianak",
    "Asia/Makassar",
    "Asia/Jayapura",
];

function Section({ icon, title, description, children, className = "" }) {
    return (
        <section
            className={`bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 space-y-4 ${className}`}
        >
            <div>
                <h2 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                    {icon}
                    {title}
                </h2>
                {description && (
                    <p className="text-sm text-slate-500 dark:text-slate-400 mt-1">
                        {description}
                    </p>
                )}
            </div>
            {children}
        </section>
    );
}

function BrandingSection({ settings, canUpdate }) {
    const form = useForm({
        website_title: settings.website_title || "",
        web_logo: null,
        remove_web_logo: false,
        favicon: null,
        remove_favicon: false,
    });
    const [logoPreview, setLogoPreview] = useState(settings.web_logo || null);
    const [faviconPreview, setFaviconPreview] = useState(settings.favicon || null);

    useEffect(() => {
        setLogoPreview(settings.web_logo || null);
        setFaviconPreview(settings.favicon || null);
    }, [settings.web_logo, settings.favicon]);

    const pickFile = (field, setPreview) => (e) => {
        const file = e.target.files[0];
        if (!file) return;
        form.setData(field, file);
        form.setData(field === "web_logo" ? "remove_web_logo" : "remove_favicon", false);
        setPreview(URL.createObjectURL(file));
    };

    const removeFile = (field, setPreview) => () => {
        form.setData(field, null);
        form.setData(field === "web_logo" ? "remove_web_logo" : "remove_favicon", true);
        setPreview(null);
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(route("settings.general.branding.update"), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset("web_logo", "favicon"),
        });
    };

    const fileField = ({ label, hint, preview, error, field, setPreview, accept }) => (
        <div className="space-y-3">
            <div className="w-32 h-32 rounded-2xl border-2 border-dashed border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 flex items-center justify-center overflow-hidden">
                {preview ? (
                    <img src={preview} alt={label} className="max-w-full max-h-full object-contain" />
                ) : (
                    <IconPhoto size={36} className="text-slate-300" />
                )}
            </div>
            <Field label={label} error={error} hint={hint}>
                <Input
                    type="file"
                    accept={accept}
                    disabled={!canUpdate}
                    onChange={pickFile(field, setPreview)}
                />
            </Field>
            {canUpdate && preview && (
                <Button type="button" variant="danger" onClick={removeFile(field, setPreview)}>
                    <IconTrash size={16} />
                    Hapus (berlaku saat disimpan)
                </Button>
            )}
        </div>
    );

    return (
        <Section
            icon={<IconPhoto size={20} className="text-primary-500" />}
            title="Title Website, Logo Web & Favicon"
            description="Title tampil di tab browser; kosong = Dikasir. Logo web tampil di sidebar, header, dan halaman login; kosong = logo bawaan. Favicon kosong = favicon bawaan. Semua metadata web hanya dari Pengaturan Umum ini, bukan Profil Toko."
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="max-w-md">
                    <Field
                        label="Title Website"
                        error={form.errors.website_title}
                        hint="Nama di tab browser, mis. nama toko. Kosongkan untuk kembali ke Dikasir. Maks 60 karakter."
                    >
                        <Input
                            value={form.data.website_title}
                            disabled={!canUpdate}
                            maxLength={60}
                            onChange={(e) => form.setData("website_title", e.target.value)}
                            placeholder="Dikasir"
                        />
                    </Field>
                </div>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    {fileField({
                        label: "Logo Web",
                        hint: "PNG/JPG/WebP/GIF, maks 2 MB.",
                        preview: logoPreview,
                        error: form.errors.web_logo,
                        field: "web_logo",
                        setPreview: setLogoPreview,
                        accept: "image/png,image/jpeg,image/webp,image/gif",
                    })}
                    {fileField({
                        label: "Favicon",
                        hint: "PNG/JPG/WebP/ICO, maks 1 MB. Disarankan persegi, mis. 64×64.",
                        preview: faviconPreview,
                        error: form.errors.favicon,
                        field: "favicon",
                        setPreview: setFaviconPreview,
                        accept: "image/png,image/jpeg,image/webp,image/x-icon,.ico",
                    })}
                </div>
                {canUpdate && (
                    <div className="flex justify-end pt-2 border-t border-slate-100 dark:border-slate-800">
                        <Button type="submit" disabled={form.processing} loading={form.processing}>
                            <IconDeviceFloppy size={18} />
                            Simpan Branding
                        </Button>
                    </div>
                )}
            </form>
        </Section>
    );
}

function NominalRow({ nominal, can, isFirst, isLast }) {
    const [amount, setAmount] = useState(String(nominal.amount));
    const [isActive, setIsActive] = useState(Boolean(nominal.is_active));
    const [error, setError] = useState(null);
    const dirty = amount !== String(nominal.amount) || isActive !== Boolean(nominal.is_active);

    const save = () => {
        setError(null);
        router.put(
            route("settings.quick-cash-nominals.update", nominal.id),
            { amount: Number(amount), is_active: isActive },
            {
                preserveScroll: true,
                onError: (errors) => setError(errors.amount || "Gagal menyimpan nominal"),
            }
        );
    };

    const move = (direction) =>
        router.post(
            route("settings.quick-cash-nominals.reorder", nominal.id),
            { direction },
            { preserveScroll: true }
        );

    return (
        <div className="flex flex-wrap items-center gap-3 py-3 border-b border-slate-100 dark:border-slate-800 last:border-0">
            <span className="w-36 font-semibold text-slate-800 dark:text-white">
                {formatRupiah(nominal.amount)}
            </span>
            <div className="w-40">
                <Input
                    type="number"
                    min="1"
                    value={amount}
                    disabled={!can.quickNominalsUpdate}
                    onChange={(e) => setAmount(e.target.value)}
                    aria-label={`Nominal ${nominal.amount}`}
                />
                {error && <p className="text-xs text-danger-500 mt-1">{error}</p>}
            </div>
            <Switch
                checked={isActive}
                disabled={!can.quickNominalsUpdate}
                onChange={(e) => setIsActive(e.target.checked)}
                label="Aktif"
            />
            <div className="flex items-center gap-1 ml-auto">
                {can.quickNominalsReorder && (
                    <>
                        <IconButton
                            type="button"
                            disabled={isFirst}
                            onClick={() => move("up")}
                            aria-label="Naikkan urutan"
                        >
                            <IconArrowUp size={16} />
                        </IconButton>
                        <IconButton
                            type="button"
                            disabled={isLast}
                            onClick={() => move("down")}
                            aria-label="Turunkan urutan"
                        >
                            <IconArrowDown size={16} />
                        </IconButton>
                    </>
                )}
                {can.quickNominalsUpdate && (
                    <Button type="button" disabled={!dirty} onClick={save}>
                        Simpan
                    </Button>
                )}
                {can.quickNominalsDelete && (
                    <IconButton
                        type="button"
                        onClick={() =>
                            router.delete(route("settings.quick-cash-nominals.destroy", nominal.id), {
                                preserveScroll: true,
                            })
                        }
                        aria-label={`Hapus nominal ${nominal.amount}`}
                    >
                        <IconTrash size={16} />
                    </IconButton>
                )}
            </div>
        </div>
    );
}

function QuickNominalsSection({ nominals, can }) {
    const [amount, setAmount] = useState("");
    const [error, setError] = useState(null);

    const add = (e) => {
        e.preventDefault();
        setError(null);
        router.post(
            route("settings.quick-cash-nominals.store"),
            { amount: Number(amount), is_active: true },
            {
                preserveScroll: true,
                onSuccess: () => setAmount(""),
                onError: (errors) => setError(errors.amount || "Gagal menambah nominal"),
            }
        );
    };

    return (
        <Section
            icon={<IconWallet size={20} className="text-primary-500" />}
            title="Nominal Cepat Tunai"
            description="Tombol nominal cepat saat pembayaran tunai di POS. Hanya nominal aktif yang tampil, sesuai urutan ini."
        >
            <div>
                {nominals.length === 0 && (
                    <p className="text-sm text-slate-500">Belum ada nominal cepat.</p>
                )}
                {nominals.map((nominal, index) => (
                    <NominalRow
                        key={`${nominal.id}-${nominal.amount}-${nominal.is_active}-${nominal.sort_order}`}
                        nominal={nominal}
                        can={can}
                        isFirst={index === 0}
                        isLast={index === nominals.length - 1}
                    />
                ))}
            </div>
            {can.quickNominalsCreate && (
                <form onSubmit={add} className="flex flex-wrap items-end gap-3 pt-2">
                    <div className="w-48">
                        <Field label="Nominal baru (Rp)" error={error}>
                            <Input
                                type="number"
                                min="1"
                                value={amount}
                                onChange={(e) => setAmount(e.target.value)}
                                placeholder="mis. 75000"
                            />
                        </Field>
                    </div>
                    <Button type="submit" disabled={!amount}>
                        <IconPlus size={16} />
                        Tambah
                    </Button>
                </form>
            )}
        </Section>
    );
}

function TransactionIdSection({ settings, canUpdate }) {
    const form = useForm({
        transaction_id_prefix: settings.transaction_id_prefix || "",
    });
    const previewPrefix = (form.data.transaction_id_prefix || "TRX").replace(/[-_]+$/, "") || "TRX";

    const submit = (e) => {
        e.preventDefault();
        form.post(route("settings.general.transaction-id.update"), {
            preserveScroll: true,
        });
    };

    return (
        <Section
            icon={<IconHash size={20} className="text-primary-500" />}
            title="Prefix ID Transaksi"
            description="Berlaku untuk transaksi baru saja; transaksi lama tidak berubah. Kosongkan untuk kembali ke TRX."
            className="h-full"
        >
            <form onSubmit={submit} className="space-y-3">
                {/* Tombol sejajar kotak input: offset label (20px) + gap Field (6px). */}
                <div className="flex items-start gap-3">
                    <div className="flex-1 min-w-0">
                        <Field
                            label="Prefix"
                            error={form.errors.transaction_id_prefix}
                            hint="Huruf/angka di awal, lalu huruf/angka/-/_ , maks 12 karakter."
                        >
                            <Input
                                value={form.data.transaction_id_prefix}
                                disabled={!canUpdate}
                                maxLength={12}
                                onChange={(e) =>
                                    form.setData("transaction_id_prefix", e.target.value)
                                }
                                placeholder="TRX"
                            />
                        </Field>
                    </div>
                    {canUpdate && (
                        <Button
                            type="submit"
                            disabled={form.processing}
                            loading={form.processing}
                            className="mt-[26px] shrink-0"
                        >
                            <IconDeviceFloppy size={18} />
                            Simpan Prefix
                        </Button>
                    )}
                </div>
                <p className="text-sm text-slate-500">
                    Contoh:{" "}
                    <span className="font-mono font-semibold text-slate-800 dark:text-white">
                        {previewPrefix}-AB12CD34EF
                    </span>
                </p>
            </form>
        </Section>
    );
}

function TimezoneSection({ settings, timezoneOptions, canUpdate }) {
    const form = useForm({ timezone: settings.timezone || "Asia/Jakarta" });
    const orderedOptions = [
        ...INDONESIA_TIMEZONES.filter((tz) => timezoneOptions.includes(tz)),
        ...timezoneOptions.filter((tz) => !INDONESIA_TIMEZONES.includes(tz)),
    ];

    const submit = (e) => {
        e.preventDefault();
        form.post(route("settings.general.timezone.update"), {
            preserveScroll: true,
        });
    };

    return (
        <Section
            icon={<IconClock size={20} className="text-primary-500" />}
            title="Zona Waktu"
            description="Waktu transaksi, struk, dan invoice ditampilkan di zona ini. Timestamp database tidak diubah."
            className="h-full"
        >
            {/* Tombol sejajar kotak select: offset label (20px) + gap Field (6px). */}
            <form onSubmit={submit} className="flex items-start gap-3">
                <div className="flex-1 min-w-0">
                    <Field label="Zona waktu tampilan" error={form.errors.timezone}>
                        <Select
                            value={form.data.timezone}
                            disabled={!canUpdate}
                            onChange={(e) => form.setData("timezone", e.target.value)}
                        >
                            {orderedOptions.map((tz) => (
                                <option key={tz} value={tz}>
                                    {tz}
                                </option>
                            ))}
                        </Select>
                    </Field>
                </div>
                {canUpdate && (
                    <Button
                        type="submit"
                        disabled={form.processing}
                        loading={form.processing}
                        className="mt-[26px] shrink-0"
                    >
                        <IconDeviceFloppy size={18} />
                        Simpan Zona Waktu
                    </Button>
                )}
            </form>
        </Section>
    );
}

function FinancialFlowSection({ settings, canUpdate }) {
    const form = useForm({
        shipping_in_revenue: settings.shipping_in_revenue !== false,
        shipping_in_profit: Boolean(settings.shipping_in_profit),
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(route("settings.general.financial-flow.update"), {
            preserveScroll: true,
        });
    };

    return (
        <Section
            icon={<IconTruckDelivery size={20} className="text-primary-500" />}
            title="Aliran Keuangan Ongkir"
            description="Menentukan ongkir masuk angka pendapatan dan/atau profit laporan. Total bayar pelanggan tidak berubah; berlaku untuk transaksi baru."
        >
            <form onSubmit={submit} className="space-y-3">
                <Switch
                    checked={form.data.shipping_in_revenue}
                    disabled={!canUpdate}
                    onChange={(e) => form.setData("shipping_in_revenue", e.target.checked)}
                    label="Ongkir masuk pendapatan"
                />
                <Switch
                    checked={form.data.shipping_in_profit}
                    disabled={!canUpdate}
                    onChange={(e) => form.setData("shipping_in_profit", e.target.checked)}
                    label="Ongkir masuk profit"
                />
                <p className="text-xs text-slate-500 dark:text-slate-400">
                    Matikan pendapatan bila ongkir hanya titipan untuk kurir. Nyalakan profit
                    bila pengantaran memakai driver sendiri dan ongkir menjadi pemasukan toko.
                    Flag kolom transaksi kustom diatur di halaman Kolom Transaksi.
                </p>
                {canUpdate && (
                    <Button type="submit" disabled={form.processing} loading={form.processing}>
                        <IconDeviceFloppy size={18} />
                        Simpan Aliran Keuangan
                    </Button>
                )}
            </form>
        </Section>
    );
}

export default function General({
    settings = {},
    quickCashNominals = [],
    timezoneOptions = [],
    can = {},
}) {
    const { flash } = usePage().props;

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    return (
        <>
            <Head title="Pengaturan Umum" />
            <div className="space-y-6">
                <PageHeader
                    title="Pengaturan Umum"
                    description="Title website, logo web, favicon, nominal cepat, prefix ID transaksi, dan zona waktu."
                />
                {can.brandingAccess && (
                    <BrandingSection settings={settings} canUpdate={can.brandingUpdate} />
                )}
                {can.quickNominalsAccess && (
                    <QuickNominalsSection nominals={quickCashNominals} can={can} />
                )}
                {can.financialFlowAccess && (
                    <FinancialFlowSection
                        settings={settings}
                        canUpdate={can.financialFlowUpdate}
                    />
                )}
                {(can.transactionIdAccess || can.timezoneAccess) && (
                    <div
                        className={`grid grid-cols-1 gap-6 ${
                            can.transactionIdAccess && can.timezoneAccess ? "lg:grid-cols-2" : ""
                        }`}
                    >
                        {can.transactionIdAccess && (
                            <TransactionIdSection
                                settings={settings}
                                canUpdate={can.transactionIdUpdate}
                            />
                        )}
                        {can.timezoneAccess && (
                            <TimezoneSection
                                settings={settings}
                                timezoneOptions={timezoneOptions}
                                canUpdate={can.timezoneUpdate}
                            />
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

General.layout = (page) => <DashboardLayout children={page} />;
