import { useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router } from "@inertiajs/react";
import Button, { buttonStyles } from "@/Components/UI/Button";
import PageHeader from "@/Components/UI/PageHeader";
import BulkProductTable from "@/Components/Products/BulkProductTable";
import {
    bulkRowPayload,
    emptyBulkRow,
    isEmptyBulkRow,
    remapBulkErrors,
} from "@/Utils/bulkProduct";
import toast from "react-hot-toast";
import { IconArrowLeft, IconDeviceFloppy } from "@tabler/icons-react";

export default function BulkCreate({ categories, units = [], defaultTaxRate = 11 }) {
    const [rows, setRows] = useState(() => [
        emptyBulkRow(defaultTaxRate),
        emptyBulkRow(defaultTaxRate),
        emptyBulkRow(defaultTaxRate),
    ]);
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);

    const changeRow = (index, field, value) =>
        setRows((prev) =>
            prev.map((row, i) => (i === index ? { ...row, [field]: value } : row))
        );

    const addRows = (count) =>
        setRows((prev) => [
            ...prev,
            ...Array.from({ length: count }, () => emptyBulkRow(defaultTaxRate)),
        ]);

    const removeRow = (index) =>
        setRows((prev) => (prev.length <= 1 ? prev : prev.filter((_, i) => i !== index)));

    const duplicateRow = (index) =>
        setRows((prev) => {
            const copy = { ...prev[index], sku: "", barcode: "" };
            delete copy._key;
            copy._key = emptyBulkRow(defaultTaxRate)._key;
            return [...prev.slice(0, index + 1), copy, ...prev.slice(index + 1)];
        });

    const submit = (e) => {
        e.preventDefault();
        const keptIndexes = rows
            .map((row, index) => (isEmptyBulkRow(row) ? null : index))
            .filter((index) => index !== null);

        if (keptIndexes.length === 0) {
            toast.error("Isi minimal satu baris produk.");
            return;
        }

        setProcessing(true);
        router.post(
            route("products.bulk-store"),
            { products: keptIndexes.map((index) => bulkRowPayload(rows[index])) },
            {
                onError: (serverErrors) => {
                    setErrors(remapBulkErrors(serverErrors, keptIndexes));
                    toast.error(
                        "Ada baris yang tidak valid. Perbaiki baris yang ditandai, belum ada produk yang tersimpan."
                    );
                },
                onFinish: () => setProcessing(false),
            }
        );
    };

    return (
        <>
            <Head title="Tambah Produk Massal" />
            <div className="mb-6">
                <Link
                    href={route("products.index")}
                    className="inline-flex items-center gap-2 text-sm text-slate-500 hover:text-primary-600 mb-3"
                >
                    <IconArrowLeft size={16} />
                    Kembali ke Produk
                </Link>
                <PageHeader
                    title="Tambah Produk Massal"
                    description="Isi banyak produk sekaligus. Baris bisa ditambah dan dikurangi tanpa batas, sekali simpan untuk semuanya. Bila ada baris tidak valid, tidak ada produk yang tersimpan sampai baris itu diperbaiki."
                />
            </div>

            <form onSubmit={submit} className="space-y-4">
                <BulkProductTable
                    rows={rows}
                    categories={categories}
                    units={units}
                    mode="create"
                    errors={errors}
                    onChange={changeRow}
                    onRemove={removeRow}
                    onDuplicate={duplicateRow}
                    onAdd={addRows}
                />
                <div className="flex justify-end gap-3">
                    <Link
                        href={route("products.index")}
                        className={buttonStyles({ variant: "secondary" })}
                    >
                        Batal
                    </Link>
                    <Button type="submit" disabled={processing}>
                        <IconDeviceFloppy size={18} />
                        {processing ? "Menyimpan..." : "Simpan Semua Produk"}
                    </Button>
                </div>
            </form>
        </>
    );
}

BulkCreate.layout = (page) => <DashboardLayout children={page} />;
