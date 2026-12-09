import { useEffect, useMemo, useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import Button, { IconButton, buttonStyles } from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import PageHeader from "@/Components/UI/PageHeader";
import SearchInput from "@/Components/UI/SearchInput";
import Select from "@/Components/UI/Select";
import EmptyState from "@/Components/UI/EmptyState";
import BulkProductTable from "@/Components/Products/BulkProductTable";
import {
    PRODUCT_SORT_OPTIONS,
    bulkRowPayload,
    remapBulkErrors,
} from "@/Utils/bulkProduct";
import { formatConversionFactor } from "@/Utils/format";
import toast from "react-hot-toast";
import {
    IconArrowLeft,
    IconDatabaseOff,
    IconDeviceFloppy,
    IconFilter,
    IconSearch,
    IconX,
} from "@tabler/icons-react";

const toRow = (product) => ({
    ...product,
    barcode: product.barcode ?? "",
    unit_id: product.unit_id ?? "",
    conversion_factor: formatConversionFactor(product.conversion_factor ?? 1),
    tax_rate: product.tax_rate ?? "",
});

export default function BulkEdit({ products, categories, units = [], filters = {} }) {
    const { flash } = usePage().props;
    const [rows, setRows] = useState(() => products.map(toRow));
    const [initialRows, setInitialRows] = useState(() => products.map(toRow));
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [search, setSearch] = useState(filters.search ?? "");
    const [showFilters, setShowFilters] = useState(false);
    const [draftCategory, setDraftCategory] = useState(filters.category_id ?? "");
    const [draftSort, setDraftSort] = useState(filters.sort ?? "");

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

    const hasActiveFilters = Boolean(filters.category_id || filters.sort);

    const applyFilters = (e) => {
        e.preventDefault();
        router.get(
            route("products.bulk-edit"),
            { search, category_id: draftCategory, sort: draftSort },
            { preserveState: false }
        );
    };

    const resetFilters = () => {
        setDraftCategory("");
        setDraftSort("");
        router.get(
            route("products.bulk-edit"),
            { search },
            { preserveState: false }
        );
    };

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
                    description={`${products.length} produk ditampilkan. Ubah langsung di tabel lalu simpan sekali untuk semua perubahan. Stok tidak diedit di sini agar mutasi stok tetap tercatat; harga produk komposit mengikuti komponennya.`}
                />
            </div>

            <div className="mb-4 flex flex-col sm:flex-row justify-between items-stretch sm:items-center gap-3">
                <form onSubmit={applyFilters} className="w-full sm:w-80">
                    <SearchInput
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        label="Cari produk"
                        placeholder="Cari nama, SKU, barcode..."
                    />
                </form>
                <Button
                    variant="secondary"
                    onClick={() => setShowFilters(!showFilters)}
                    className={
                        showFilters || hasActiveFilters
                            ? "border-primary-200 bg-primary-50 text-primary-700 dark:border-primary-800 dark:bg-primary-950/50 dark:text-primary-400"
                            : ""
                    }
                >
                    <IconFilter size={18} />
                    <span>Filter</span>
                    {hasActiveFilters && (
                        <span className="w-2 h-2 rounded-full bg-primary-500"></span>
                    )}
                </Button>
            </div>

            {showFilters && (
                <div className="mb-4 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 animate-slide-up">
                    <form onSubmit={applyFilters}>
                        <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                            <Field label="Kategori">
                                <Select
                                    aria-label="Filter kategori produk"
                                    value={draftCategory}
                                    onChange={(e) => setDraftCategory(e.target.value)}
                                    className="h-11"
                                >
                                    <option value="">Semua Kategori</option>
                                    {categories.map((category) => (
                                        <option key={category.id} value={category.id}>
                                            {category.name}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <Field label="Sortir">
                                <Select
                                    aria-label="Sortir produk"
                                    value={draftSort}
                                    onChange={(e) => setDraftSort(e.target.value)}
                                    className="h-11"
                                >
                                    {PRODUCT_SORT_OPTIONS.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.value === ""
                                                ? "Nama A ke Z (bawaan)"
                                                : option.label}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                            <div className="flex items-end gap-2">
                                <Button type="submit" className="flex-1">
                                    <IconSearch size={18} />
                                    <span>Cari</span>
                                </Button>
                                {hasActiveFilters && (
                                    <IconButton
                                        label="Reset filter"
                                        variant="secondary"
                                        onClick={resetFilters}
                                    >
                                        <IconX size={18} />
                                    </IconButton>
                                )}
                            </div>
                        </div>
                    </form>
                </div>
            )}

            {rows.length > 0 ? (
                <form onSubmit={submit} className="space-y-4">
                    <BulkProductTable
                        rows={rows}
                        categories={categories}
                        units={units}
                        mode="edit"
                        errors={errors}
                        onChange={changeRow}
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
                    title="Tidak Ada Produk"
                    description="Tidak ada produk yang cocok dengan pencarian/filter ini."
                    className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800"
                />
            )}
        </>
    );
}

BulkEdit.layout = (page) => <DashboardLayout children={page} />;
