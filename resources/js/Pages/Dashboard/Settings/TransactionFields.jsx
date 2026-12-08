import { useEffect, useState } from "react";
import { Head, usePage, router } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import {
    IconListDetails,
    IconPlus,
    IconPencil,
    IconTrash,
    IconArrowUp,
    IconArrowDown,
} from "@tabler/icons-react";
import toast from "react-hot-toast";
import Button, { IconButton } from "@/Components/UI/Button";
import Checkbox from "@/Components/UI/Checkbox";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import PageHeader from "@/Components/UI/PageHeader";

const emptyForm = {
    name: "",
    type: "add",
    value_mode: "both",
    is_visible: true,
    masuk_pendapatan: true,
    masuk_profit: false,
};

const typeLabels = { add: "Penambahan (+)", subtract: "Pengurangan (-)" };
const modeLabels = { nominal: "Rupiah (Rp)", percent: "Persen (%)", both: "Rp / % (toggle)" };

const firstErrorMessage = (errors, fallback) => {
    const first = errors ? Object.values(errors).flat()[0] : null;
    return first || fallback;
};

export default function TransactionFields({ fields = [], can = {} }) {
    const { flash, errors: pageErrors } = usePage().props;
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const [confirming, setConfirming] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [errors, setErrors] = useState(() => pageErrors || {});

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const resetForm = () => {
        setForm(emptyForm);
        setErrors({});
        setEditing(null);
        setShowForm(false);
    };

    const openEdit = (field) => {
        setEditing(field);
        setForm({
            name: field.name,
            type: field.type,
            value_mode: field.value_mode,
            is_visible: Boolean(field.is_visible),
            masuk_pendapatan: field.masuk_pendapatan !== false,
            masuk_profit: Boolean(field.masuk_profit),
        });
        setErrors({});
        setShowForm(true);
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        setErrors({});
        const options = {
            preserveScroll: true,
            onError: (err) => {
                setErrors(err);
                toast.error(
                    firstErrorMessage(
                        err,
                        editing
                            ? "Gagal memperbarui kolom transaksi."
                            : "Gagal menambahkan kolom transaksi."
                    )
                );
            },
            onSuccess: () => resetForm(),
        };
        if (editing) {
            router.put(route("settings.transaction-fields.update", editing.id), form, options);
        } else {
            router.post(route("settings.transaction-fields.store"), form, options);
        }
    };

    const handleDelete = () => {
        router.delete(route("settings.transaction-fields.destroy", confirming.id), {
            preserveScroll: true,
            onError: (err) =>
                toast.error(
                    firstErrorMessage(err, "Gagal menghapus kolom transaksi.")
                ),
        });
        setConfirming(null);
    };

    const move = (field, direction) => {
        router.post(
            route("settings.transaction-fields.reorder", field.id),
            { direction },
            {
                preserveScroll: true,
                onError: (err) =>
                    toast.error(
                        firstErrorMessage(
                            err,
                            direction === "up"
                                ? "Gagal memindahkan kolom transaksi ke atas."
                                : "Gagal memindahkan kolom transaksi ke bawah."
                        )
                    ),
            }
        );
    };

    return (
        <>
            <Head title="Kolom Transaksi" />

            <PageHeader
                className="mb-6"
                title="Kolom Transaksi"
                description="Kolom custom di checkout (penambahan/pengurangan, Rp/%). Urutan tampil mengikuti urutan di sini; kolom tersembunyi tidak tampil di kasir."
            />

            <div className="max-w-4xl space-y-6">
                <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <div className="p-4 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between">
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            Daftar Kolom ({fields.length})
                        </h3>
                        {can.create && (
                            <Button
                                size="sm"
                                onClick={() => { resetForm(); setShowForm(true); }}
                            >
                                <IconPlus size={18} />
                                Tambah Kolom
                            </Button>
                        )}
                    </div>

                    {fields.length > 0 ? (
                        <div className="divide-y divide-slate-200 dark:divide-slate-800">
                            {fields.map((field, index) => (
                                <div key={field.id} className="p-4 flex items-center gap-4">
                                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                        <IconListDetails size={22} className="text-slate-500" />
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center gap-2">
                                            <p className="font-semibold text-slate-800 dark:text-white truncate">
                                                {field.name}
                                            </p>
                                            {!field.is_visible && (
                                                <span className="px-2 py-0.5 rounded-lg text-xs font-medium bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                                                    Tersembunyi
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-sm text-slate-500 dark:text-slate-400">
                                            {typeLabels[field.type]} • {modeLabels[field.value_mode]}
                                            {" • "}
                                            {field.masuk_pendapatan !== false
                                                ? "masuk pendapatan"
                                                : "tidak masuk pendapatan"}
                                            {" • "}
                                            {field.masuk_profit
                                                ? "masuk profit"
                                                : "tidak masuk profit"}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        {can.reorder && (
                                            <>
                                                <IconButton
                                                    onClick={() => move(field, "up")}
                                                    disabled={index === 0}
                                                    label="Naik"
                                                >
                                                    <IconArrowUp size={18} />
                                                </IconButton>
                                                <IconButton
                                                    onClick={() => move(field, "down")}
                                                    disabled={index === fields.length - 1}
                                                    label="Turun"
                                                >
                                                    <IconArrowDown size={18} />
                                                </IconButton>
                                            </>
                                        )}
                                        {can.update && (
                                            <IconButton onClick={() => openEdit(field)} label="Ubah">
                                                <IconPencil size={18} />
                                            </IconButton>
                                        )}
                                        {can.delete && (
                                            <IconButton onClick={() => setConfirming(field)} label="Hapus">
                                                <IconTrash size={18} />
                                            </IconButton>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <p className="p-4 text-sm text-slate-500 dark:text-slate-400">
                            Belum ada kolom custom. Tambahkan kolom pertama untuk tampil di checkout.
                        </p>
                    )}
                </div>

                {showForm && (
                    <form
                        onSubmit={handleSubmit}
                        className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 space-y-4"
                    >
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            {editing ? "Ubah Kolom" : "Tambah Kolom"}
                        </h3>
                        <Field label="Nama Kolom" error={errors.name}>
                            <Input
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                placeholder="mis. Biaya Layanan"
                            />
                        </Field>
                        <Field label="Jenis" error={errors.type}>
                            <Select
                                value={form.type}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        type: e.target.value,
                                        // Default aliran keuangan per jenis kolom.
                                        masuk_profit: e.target.value === "subtract",
                                    })
                                }
                                className="h-10 w-full"
                            >
                                <option value="add">Penambahan (+)</option>
                                <option value="subtract">Pengurangan (-)</option>
                            </Select>
                        </Field>
                        <Field label="Mode Nilai" error={errors.value_mode}>
                            <Select
                                value={form.value_mode}
                                onChange={(e) => setForm({ ...form, value_mode: e.target.value })}
                                className="h-10 w-full"
                            >
                                <option value="nominal">Rupiah saja (Rp)</option>
                                <option value="percent">Persen saja (%)</option>
                                <option value="both">Keduanya (toggle Rp/%)</option>
                            </Select>
                        </Field>
                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                            <Checkbox
                                checked={form.is_visible}
                                onChange={(e) => setForm({ ...form, is_visible: e.target.checked })}
                            />
                            Tampilkan di checkout
                        </label>
                        <div className="rounded-xl border border-slate-200 dark:border-slate-800 p-3 space-y-2">
                            <p className="text-sm font-medium text-slate-700 dark:text-slate-300">
                                Aliran keuangan
                            </p>
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <Checkbox
                                    checked={form.masuk_pendapatan}
                                    disabled={!can.financialFlow}
                                    onChange={(e) =>
                                        setForm({ ...form, masuk_pendapatan: e.target.checked })
                                    }
                                />
                                Masuk pendapatan laporan
                            </label>
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <Checkbox
                                    checked={form.masuk_profit}
                                    disabled={!can.financialFlow}
                                    onChange={(e) =>
                                        setForm({ ...form, masuk_profit: e.target.checked })
                                    }
                                />
                                {form.type === "subtract"
                                    ? "Mengurangi profit laporan"
                                    : "Menambah profit laporan"}
                            </label>
                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                Berlaku untuk transaksi baru; laporan transaksi lama tidak berubah.
                                {!can.financialFlow &&
                                    " Hanya manager/super-admin yang dapat mengubah aliran keuangan."}
                            </p>
                        </div>
                        <div className="flex gap-2">
                            <Button type="submit" size="sm">
                                Simpan
                            </Button>
                            <Button type="button" size="sm" variant="secondary" onClick={resetForm}>
                                Batal
                            </Button>
                        </div>
                    </form>
                )}
            </div>

            <ConfirmDialog
                open={Boolean(confirming)}
                onClose={() => setConfirming(null)}
                onConfirm={handleDelete}
                title="Hapus Kolom"
                description={`Hapus kolom "${confirming?.name}"? Struk lama tetap menampilkan snapshot kolom ini.`}
            />
        </>
    );
}

TransactionFields.layout = (page) => <DashboardLayout children={page} />;
