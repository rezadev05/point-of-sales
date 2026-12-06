import { useEffect, useState } from "react";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button, { IconButton } from "@/Components/UI/Button";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Modal from "@/Components/UI/Modal";
import Textarea from "@/Components/UI/Textarea";
import PageHeader from "@/Components/UI/PageHeader";
import EmptyState from "@/Components/UI/EmptyState";
import { IconPencil, IconTrash, IconPlus } from "@tabler/icons-react";
import toast from "react-hot-toast";
import { useAuthorization } from "@/Utils/authorization";
import { useTranslation } from "react-i18next";

const firstErrorMessage = (errors, fallback) => {
    const first = errors ? Object.values(errors).flat()[0] : null;
    return first || fallback;
};

export default function SuppliersIndex({ suppliers = [] }) {
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const { t } = useTranslation();
    const [dialogOpen, setDialogOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [confirming, setConfirming] = useState(null);
    const canManageSuppliers = can("suppliers-access");
    const {
        data,
        setData,
        post,
        put,
        processing,
        errors,
        reset,
        clearErrors,
    } = useForm({
        name: "",
        phone: "",
        email: "",
        address: "",
    });

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const openCreate = () => {
        setEditing(null);
        reset();
        clearErrors();
        setDialogOpen(true);
    };

    const openEdit = (supplier) => {
        setEditing(supplier.id);
        setData({
            name: supplier.name || "",
            phone: supplier.phone || "",
            email: supplier.email || "",
            address: supplier.address || "",
        });
        clearErrors();
        setDialogOpen(true);
    };

    const closeDialog = () => {
        if (processing) return;
        setDialogOpen(false);
        setEditing(null);
        reset();
        clearErrors();
    };

    const submit = (e) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setDialogOpen(false);
                setEditing(null);
                reset();
                clearErrors();
            },
            // Dialog tetap terbuka: error per-field tampil di form dan
            // toast memastikan kegagalan tambah/edit terlihat. Info
            // berhasil datang dari flash controller.
            onError: (formErrors) =>
                toast.error(
                    firstErrorMessage(
                        formErrors,
                        editing
                            ? "Gagal memperbarui supplier."
                            : "Gagal menambahkan supplier."
                    )
                ),
        };
        if (editing) {
            put(route("suppliers.update", editing), options);
        } else {
            post(route("suppliers.store"), options);
        }
    };

    const remove = () => {
        router.delete(route("suppliers.destroy", confirming.id), {
            preserveScroll: true,
            onError: (formErrors) =>
                toast.error(
                    firstErrorMessage(formErrors, "Gagal menghapus supplier.")
                ),
        });
        setConfirming(null);
    };

    return (
        <>
            <Head title="Supplier" />
            <div className="space-y-6">
                <PageHeader
                    title="Supplier"
                    description="Data pemasok untuk pencatatan hutang."
                    actions={
                        canManageSuppliers && (
                            <Button onClick={openCreate}>
                                <IconPlus size={16} />
                                Tambah Supplier
                            </Button>
                        )
                    }
                />

                <div className="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl divide-y divide-slate-100 dark:divide-slate-800">
                    {suppliers.length ? (
                        suppliers.map((sup) => (
                            <div
                                key={sup.id}
                                className="p-4 flex items-center justify-between"
                            >
                                <div>
                                    <p className="text-sm font-semibold text-slate-800 dark:text-white">
                                        {sup.name}
                                    </p>
                                    <p className="text-xs text-slate-500">
                                        {sup.phone || "-"} • {sup.email || "-"}
                                    </p>
                                    {sup.address && (
                                        <p className="text-xs text-slate-500">
                                            {sup.address}
                                        </p>
                                    )}
                                </div>
                                <div className="flex items-center gap-2">
                                    {canManageSuppliers && (
                                        <>
                                            <IconButton
                                                label={`Edit ${sup.name}`}
                                                variant="ghost"
                                                onClick={() => openEdit(sup)}
                                            >
                                                <IconPencil size={16} />
                                            </IconButton>
                                            <IconButton
                                                label={`Hapus ${sup.name}`}
                                                variant="ghost"
                                                onClick={() =>
                                                    setConfirming(sup)
                                                }
                                                className="text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/30"
                                            >
                                                <IconTrash size={16} />
                                            </IconButton>
                                        </>
                                    )}
                                </div>
                            </div>
                        ))
                    ) : (
                        <EmptyState
                            title="Belum ada supplier."
                            description="Belum ada supplier."
                        />
                    )}
                </div>

                {canManageSuppliers && (
                    <Modal
                        open={dialogOpen}
                        onClose={closeDialog}
                        title={editing ? "Edit Supplier" : "Tambah Supplier"}
                    >
                        <form onSubmit={submit} className="space-y-4">
                            <Field label="Nama" error={errors.name} required>
                                <Input
                                    value={data.name}
                                    onChange={(e) =>
                                        setData("name", e.target.value)
                                    }
                                    required
                                />
                            </Field>
                            <Field label="Telepon" error={errors.phone}>
                                <Input
                                    value={data.phone}
                                    onChange={(e) =>
                                        setData("phone", e.target.value)
                                    }
                                />
                            </Field>
                            <Field label="Email" error={errors.email}>
                                <Input
                                    type="email"
                                    value={data.email}
                                    onChange={(e) =>
                                        setData("email", e.target.value)
                                    }
                                />
                            </Field>
                            <Field label="Alamat" error={errors.address}>
                                <Textarea
                                    rows={3}
                                    value={data.address}
                                    onChange={(e) =>
                                        setData("address", e.target.value)
                                    }
                                />
                            </Field>
                            <div className="flex justify-end gap-2 pt-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={closeDialog}
                                    disabled={processing}
                                >
                                    {t("common.buttons.cancel")}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={processing}
                                    loading={processing}
                                >
                                    {editing
                                        ? "Update"
                                        : t("common.buttons.save")}
                                </Button>
                            </div>
                        </form>
                    </Modal>
                )}

                <ConfirmDialog
                    open={Boolean(confirming)}
                    onClose={() => setConfirming(null)}
                    onConfirm={remove}
                    title="Hapus Supplier"
                    description={`Hapus supplier "${confirming?.name}"?`}
                />
            </div>
        </>
    );
}

SuppliersIndex.layout = (page) => <DashboardLayout children={page} />;
