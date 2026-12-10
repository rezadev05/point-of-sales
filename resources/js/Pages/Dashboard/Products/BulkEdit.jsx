import { useEffect, useMemo, useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import Button, { buttonStyles } from "@/Components/UI/Button";
import PageHeader from "@/Components/UI/PageHeader";
import SearchInput from "@/Components/UI/SearchInput";
import EmptyState from "@/Components/UI/EmptyState";
import BulkProductTable from "@/Components/Products/BulkProductTable";
import { bulkRowPayload, remapBulkErrors } from "@/Utils/bulkProduct";
import { formatConversionFactor } from "@/Utils/format";
import toast from "react-hot-toast";
import {
    IconArrowLeft,
    IconDatabaseOff,
    IconDeviceFloppy,
    IconPencil,
} from "@tabler/icons-react";

const toRow = (product) => ({
    ...product,
    barcode: product.barcode ?? "",
    unit_id: product.unit_id ?? "",
    conversion_factor: formatConversionFactor(product.conversion_factor ?? 1),
    tax_rate: product.tax_rate ?? "",
});

export default function BulkEdit({ products, categories, units = [] }) {
    const { flash } = usePage().props;
    const [rows, setRows] = useState(() => products.map(toRow));
    const [initialRows, setInitialRows] = useState(() => products.map(toRow));
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [search, setSearch] = useState("");

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash?.success, flash?.error]);

    useEffect(() => {
        setRows(products.map(toRow));
        setInitialRows(products.map(toRow));
        setErrors({});
    }, [products]);

    const dirtyIndexes = useMemo(
        () =>
            rows
                .map((row, index) =>
                    JSON.stringify(row) !== JSON.stringify(initialRows[index])
                        ? index
                        : null
                )
                .filter((index) => index !== null),
        [rows, initialRows]
    );

    // Pencarian lokal di dalam daftar terpilih saja: perubahan yang belum
    // disimpan tidak hilang karena tidak ada muat ulang halaman.
    const visibleEntries = useMemo(() => {
        const keyword = search.trim().toLowerCase();
        return rows
            .map((row, index) => ({ row, index }))
            .filter(
                ({ row }) =>
                    !keyword ||
                    [row.title, row.sku, row.barcode]
                        .filter(Boolean)
                        .some((value) =>
                            String(value).toLowerCase().includes(keyword)
                        )
            );
    }, [rows, search]);

    const visibleErrors = useMemo(() => {
        const mapped = {};
        visibleEntries.forEach(({ index }, visibleIndex) => {
            Object.entries(errors).forEach(([key, message]) => {
                const prefix = `products.${index}.`;
                if (key.startsWith(prefix)) {
                    mapped[`products.${visibleIndex}.${key.slice(prefix.length)}`] =
                        message;
                }
            });
        });
        return mapped;
    }, [errors, visibleEntries]);

    const changeRow = (index, field, value) =>
        setRows((prev) =>
            prev.map((row, i) => (i === index ? { ...row, [field]: value } : row))
        );

    const submit = (e) => {
        e.preventDefault();
        if (dirtyIndexes.length === 0) {
            toast.error("Belum ada perubahan untuk disimpan.");
            return;
        }

        setProcessing(true);
        router.put(
            route("products.bulk-update"),
            { products: dirtyIndexes.map((index) => bulkRowPayload(rows[index])) },
            {
                preserveState: true,
                onError: (serverErrors) => {
                    setErrors(remapBulkErrors(serverErrors, dirtyIndexes));
                    toast.error(
                        "Ada baris yang tidak valid. Perbaiki baris yang ditandai, belum ada perubahan yang tersimpan."
                    );
                },
                onFinish: () => setProcessing(false),
            }
        );
    };

    return (
        <>
            <Head title="Edit Produk Massal" />
            <div className="mb-6">
                <Link
                    href={route("products.index")}
                    className="inline-flex items-center gap-2 text-sm text-slate-500 hover:text-primary-600 mb-3"
                >
                    <IconArrowLeft size={16} />
                    Kembali ke Produk
                </Link>
                <PageHeader
                    title="Edit Produk Massal"
                    description={
                        products.length > 0
                            ? `${products.length} produk terpilih untuk diedit. Ubah langsung di tabel lalu simpan sekali untuk semua perubahan. Stok tidak diedit di sini agar mutasi stok tetap tercatat; harga produk komposit mengikuti komponennya.`
                            : "Edit massal hanya untuk produk yang dipilih dari daftar produk."
                    }
                />
            </div>

            {products.length === 0 ? (
                <EmptyState
                    icon={IconPencil}
                    title="Belum Ada Produk Terpilih"
                    description="Pilih produk dulu dengan checkbox di daftar produk, lalu buka menu Aksi dan pilih Edit Massal."
                    className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800"
                    action={
                        <Link
                            href={route("products.index")}
                            className={buttonStyles()}
                        >
                            <IconArrowLeft size={18} />
                            Ke Daftar Produk
                        </Link>
                    }
                />
            ) : (
                <>
                    <div className="mb-4 flex flex-col sm:flex-row sm:items-center gap-3">
                        <div className="w-full sm:w-80">
                            <SearchInput
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                label="Cari di produk terpilih"
                                placeholder="Cari di produk terpilih..."
                            />
                        </div>
                        <span className="inline-flex w-fit items-center gap-2 rounded-full bg-primary-50 px-3 py-1 text-sm font-medium text-primary-700 dark:bg-primary-950/50 dark:text-primary-400">
                            {products.length} produk terpilih
                        </span>
                    </div>

                    {visibleEntries.length > 0 ? (
                        <form onSubmit={submit} className="space-y-4">
                            <BulkProductTable
                                rows={visibleEntries.map(({ row }) => row)}
                                categories={categories}
                                units={units}
                                mode="edit"
                                errors={visibleErrors}
                                onChange={(visibleIndex, field, value) =>
                                    changeRow(
                                        visibleEntries[visibleIndex].index,
                                        field,
                                        value
                                    )
                                }
                            />
                            <div className="flex flex-wrap items-center justify-end gap-3">
                                <span className="text-sm text-slate-500 dark:text-slate-400">
                                    {dirtyIndexes.length} produk berubah
                                </span>
                                <Link
                                    href={route("products.index")}
                                    className={buttonStyles({ variant: "secondary" })}
                                >
                                    Batal
                                </Link>
                                <Button
                                    type="submit"
                                    disabled={processing || dirtyIndexes.length === 0}
                                >
                                    <IconDeviceFloppy size={18} />
                                    {processing ? "Menyimpan..." : "Simpan Semua Perubahan"}
                                </Button>
                            </div>
                        </form>
                    ) : (
                        <EmptyState
                            icon={IconDatabaseOff}
                            title="Tidak Ditemukan"
                            description="Tidak ada produk terpilih yang cocok dengan pencarian ini."
                            className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800"
                        />
                    )}
                </>
            )}
        </>
    );
}

BulkEdit.layout = (page) => <DashboardLayout children={page} />;
