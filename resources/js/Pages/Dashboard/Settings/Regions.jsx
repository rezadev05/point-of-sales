import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { Head, usePage, router } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import {
    IconMapPin,
    IconPlus,
    IconPencil,
    IconTrash,
    IconChevronRight,
} from "@tabler/icons-react";
import toast from "react-hot-toast";
import { useAuthorization } from "@/Utils/authorization";
import Pagination from "@/Components/App/Pagination";
import Button, { IconButton } from "@/Components/UI/Button";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import SearchInput from "@/Components/UI/SearchInput";

export default function Regions({
    level,
    levelLabel,
    childLevel,
    childLabel,
    parent,
    breadcrumb = [],
    items,
    filters,
}) {
    const { t } = useTranslation();
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const canCreate = can("regions-create");
    const canUpdate = can("regions-update");
    const canDelete = can("regions-delete");

    const rows = items?.data ?? [];
    const [search, setSearch] = useState(filters?.search ?? "");
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const [confirming, setConfirming] = useState(null);
    const [name, setName] = useState("");
    const [errors, setErrors] = useState({});

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const visit = (params) => {
        router.get(route("regions.index"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleSearch = (e) => {
        e.preventDefault();
        visit({ level, parent: parent?.code, search: search || undefined });
    };

    const openChildren = (item) => {
        visit({ level: childLevel, parent: item.code });
    };

    const openBreadcrumb = (crumb, index) => {
        // Crumb terakhir adalah induk level saat ini; klik crumb membuka
        // daftar level di bawahnya, crumb awal kembali ke provinsi.
        if (index === breadcrumb.length - 1) return;
        const next = breadcrumb[index + 1];
        visit({ level: next.level, parent: crumb.code });
    };

    const resetForm = () => {
        setName("");
        setErrors({});
        setEditing(null);
        setShowForm(false);
    };

    const openEdit = (item) => {
        setEditing(item);
        setName(item.name);
        setErrors({});
        setShowForm(true);
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        setErrors({});

        if (editing) {
            router.put(
                route("regions.update", { level, code: editing.code }),
                { name },
                {
                    preserveScroll: true,
                    onError: (err) => setErrors(err),
                    onSuccess: () => resetForm(),
                },
            );
        } else {
            router.post(
                route("regions.store"),
                { level, parent_code: parent?.code, name },
                {
                    preserveScroll: true,
                    onError: (err) => setErrors(err),
                    onSuccess: () => resetForm(),
                },
            );
        }
    };

    const handleDelete = () => {
        router.delete(route("regions.destroy", { level, code: confirming.code }), {
            preserveScroll: true,
        });
        setConfirming(null);
    };

    return (
        <>
            <Head title="Data Wilayah" />

            <PageHeader
                className="mb-6"
                title="Data Wilayah"
                description="Master provinsi, kabupaten/kota, kecamatan, dan kelurahan/desa untuk alamat pelanggan"
            />

            <div className="w-full space-y-6">
                <nav
                    aria-label="Jenjang wilayah"
                    className="flex flex-wrap items-center gap-1 text-sm"
                >
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => visit({ level: "province" })}
                        className={level === "province" ? "font-semibold" : ""}
                    >
                        Provinsi
                    </Button>
                    {breadcrumb.map((crumb, index) => (
                        <span key={crumb.code} className="flex items-center gap-1">
                            <IconChevronRight size={16} className="text-slate-400" />
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => openBreadcrumb(crumb, index)}
                                className={
                                    index === breadcrumb.length - 1
                                        ? "font-semibold"
                                        : ""
                                }
                            >
                                {crumb.name}
                            </Button>
                        </span>
                    ))}
                    <span className="flex items-center gap-1">
                        <IconChevronRight size={16} className="text-slate-400" />
                        <span className="px-2 font-semibold text-slate-800 dark:text-white">
                            {levelLabel}
                        </span>
                    </span>
                </nav>

                <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <div className="p-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            Daftar {levelLabel}
                            {parent ? ` di ${parent.name}` : ""} ({items?.total ?? rows.length})
                        </h3>
                        <div className="flex flex-wrap items-center gap-3">
                            <form onSubmit={handleSearch} className="flex items-center gap-2">
                                <SearchInput
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onClear={() => {
                                        setSearch("");
                                        visit({ level, parent: parent?.code });
                                    }}
                                    placeholder={`Cari ${levelLabel.toLowerCase()}...`}
                                    aria-label={`Cari ${levelLabel}`}
                                />
                                <Button type="submit" variant="secondary" size="sm">
                                    Cari
                                </Button>
                            </form>
                            {canCreate && (
                                <Button
                                    size="sm"
                                    onClick={() => {
                                        resetForm();
                                        setShowForm(true);
                                    }}
                                >
                                    <IconPlus size={18} />
                                    Tambah {levelLabel}
                                </Button>
                            )}
                        </div>
                    </div>

                    {rows.length > 0 ? (
                        <div className="divide-y divide-slate-200 dark:divide-slate-800">
                            {rows.map((item) => (
                                <div key={item.code} className="p-4 flex items-center gap-4">
                                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                        <IconMapPin size={22} className="text-slate-500" />
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center gap-2">
                                            <p className="font-semibold text-slate-800 dark:text-white truncate">
                                                {item.name}
                                            </p>
                                            <span className="px-2 py-0.5 rounded-lg text-xs font-medium bg-accent-100 text-accent-700 dark:bg-accent-900/30 dark:text-accent-400">
                                                {item.code}
                                            </span>
                                        </div>
                                        <p className="text-sm text-slate-500 dark:text-slate-400">
                                            {[
                                                childLabel
                                                    ? `${item.children_count} ${childLabel.toLowerCase()}`
                                                    : null,
                                                item.customers_count > 0
                                                    ? `dipakai ${item.customers_count} pelanggan`
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(" • ")}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2 shrink-0">
                                        {childLevel && (
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => openChildren(item)}
                                            >
                                                Lihat {childLabel}
                                                <IconChevronRight size={16} />
                                            </Button>
                                        )}
                                        {canUpdate && (
                                            <IconButton
                                                label={`Edit ${item.name}`}
                                                variant="ghost"
                                                onClick={() => openEdit(item)}
                                            >
                                                <IconPencil size={18} />
                                            </IconButton>
                                        )}
                                        {canDelete && (
                                            <IconButton
                                                label={`Hapus ${item.name}`}
                                                variant="ghost"
                                                onClick={() => setConfirming(item)}
                                                className="text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/20"
                                            >
                                                <IconTrash size={18} />
                                            </IconButton>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="p-8 text-center">
                            <IconMapPin size={48} className="mx-auto text-slate-300 dark:text-slate-600 mb-3" />
                            <p className="text-slate-500 dark:text-slate-400">
                                Belum ada {levelLabel.toLowerCase()}
                                {parent ? ` di ${parent.name}` : ""}
                            </p>
                        </div>
                    )}

                    {items?.links && (
                        <div className="p-4 border-t border-slate-200 dark:border-slate-800">
                            <Pagination links={items.links} />
                        </div>
                    )}
                </div>

                {showForm && (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 space-y-4">
                        <h3 className="font-semibold text-slate-800 dark:text-white">
                            {editing
                                ? `Edit ${levelLabel}`
                                : `Tambah ${levelLabel} Baru`}
                            {parent ? ` di ${parent.name}` : ""}
                        </h3>
                        <form onSubmit={handleSubmit} className="space-y-4">
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <Field label={`Nama ${levelLabel}`} error={errors.name}>
                                    <Input
                                        placeholder={`Nama ${levelLabel.toLowerCase()}`}
                                        value={name}
                                        onChange={(e) => setName(e.target.value)}
                                    />
                                </Field>
                                <Field label="Kode Wilayah">
                                    <Input
                                        value={editing ? editing.code : "Dibuat otomatis"}
                                        disabled
                                        readOnly
                                    />
                                </Field>
                            </div>
                            <div className="flex items-center gap-3">
                                <Button type="submit">
                                    {editing ? "Update" : t("common.buttons.save")}
                                </Button>
                                <Button variant="secondary" onClick={resetForm}>
                                    {t("common.buttons.cancel")}
                                </Button>
                            </div>
                        </form>
                    </div>
                )}

                <ConfirmDialog
                    open={Boolean(confirming)}
                    onClose={() => setConfirming(null)}
                    onConfirm={handleDelete}
                    title={`Hapus ${levelLabel}`}
                    description={`Hapus ${levelLabel.toLowerCase()} ${confirming?.name}?`}
                />
            </div>
        </>
    );
}

Regions.layout = (page) => <DashboardLayout children={page} />;
