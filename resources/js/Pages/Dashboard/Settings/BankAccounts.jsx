import { useEffect, useState } from "react";
import { Head, usePage, router, Link } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import {
    IconBuildingBank,
    IconPlus,
    IconPencil,
    IconTrash,
    IconGripVertical,
} from "@tabler/icons-react";
import toast from "react-hot-toast";
import { useAuthorization } from "@/Utils/authorization";
import { IconButton, buttonStyles } from "@/Components/UI/Button";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import PageHeader from "@/Components/UI/PageHeader";
import Switch from "@/Components/UI/Switch";
import { post } from "@/Services/http";
import { usePasswordConfirm } from "@/Hooks/usePasswordConfirm";

const firstErrorMessage = (errors, fallback) => {
    const first = errors ? Object.values(errors).flat()[0] : null;
    return first || fallback;
};

export default function BankAccounts({ bankAccounts = [] }) {
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const [confirming, setConfirming] = useState(null);
    const [accounts, setAccounts] = useState(bankAccounts);
    const [draggedId, setDraggedId] = useState(null);
    const [dropTarget, setDropTarget] = useState(null);
    const { confirmWithPassword, passwordConfirmDialog } = usePasswordConfirm();
    const canUpdatePaymentSettings = can("payment-settings-update");
    const canReorder = canUpdatePaymentSettings && accounts.length > 1;

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    // Sinkronkan data dari server (toggle/hapus/tambah) tanpa mengacak
    // urutan lokal yang sudah tersimpan.
    useEffect(() => {
        setAccounts((previous) => {
            const byId = new Map(bankAccounts.map((bank) => [bank.id, bank]));
            const kept = previous
                .filter((bank) => byId.has(bank.id))
                .map((bank) => byId.get(bank.id));
            const keptIds = new Set(kept.map((bank) => bank.id));
            const added = bankAccounts.filter((bank) => !keptIds.has(bank.id));

            return [...kept, ...added];
        });
    }, [bankAccounts]);

    const handleDelete = () => {
        const bank = confirming;
        setConfirming(null);
        confirmWithPassword(
            (password, makeCallbacks) =>
                router.delete(route("settings.bank-accounts.destroy", bank.id), {
                    data: { current_password: password },
                    ...makeCallbacks({
                        onError: (errors) =>
                            toast.error(
                                firstErrorMessage(
                                    errors,
                                    "Gagal menghapus rekening bank."
                                )
                            ),
                    }),
                }),
            {
                description:
                    "Masukkan password akun Anda untuk menghapus rekening bank ini.",
                confirmLabel: "Konfirmasi & Hapus",
            }
        );
    };

    const handleToggle = (bank) => {
        confirmWithPassword(
            (password, makeCallbacks) =>
                router.patch(
                    route("settings.bank-accounts.toggle", bank.id),
                    { current_password: password },
                    makeCallbacks({
                        onError: (errors) =>
                            toast.error(
                                firstErrorMessage(
                                    errors,
                                    "Gagal mengubah status rekening bank."
                                )
                            ),
                    })
                ),
            {
                description: `Masukkan password akun Anda untuk ${
                    bank.is_active ? "menonaktifkan" : "mengaktifkan"
                } rekening bank ini.`,
                confirmLabel: "Konfirmasi",
            }
        );
    };

    // Tampilkan urutan baru lalu minta konfirmasi password lewat dialog di
    // halaman ini. Urutan + password dikirim sekali saat dialog
    // dikonfirmasi, jadi tidak ada redirect confirm password yang membuang
    // payload urutan.
    const proposeOrder = (nextAccounts) => {
        const order = nextAccounts.map((bank) => bank.id);
        if (order.every((id, index) => id === accounts[index]?.id)) return;

        const previous = accounts;
        setAccounts(nextAccounts);
        confirmWithPassword(
            async (password) => {
                try {
                    const response = await post(
                        route("settings.bank-accounts.order"),
                        {
                            order,
                            current_password: password,
                        }
                    );
                    const byId = new Map(
                        previous.map((bank) => [bank.id, bank])
                    );
                    setAccounts(order.map((id) => byId.get(id)));
                    toast.success(
                        response?.data?.message ||
                            "Urutan rekening bank berhasil disimpan."
                    );
                } catch (error) {
                    // Gagal/password salah: kembalikan urutan semula,
                    // error tampil di dialog yang tetap terbuka dan
                    // sebagai toast agar kegagalan tidak terlewat.
                    setAccounts(previous);
                    toast.error(
                        firstErrorMessage(
                            error?.errors,
                            error?.message ||
                                "Gagal menyimpan urutan rekening bank."
                        )
                    );
                    throw error;
                }
            },
            {
                description:
                    "Masukkan password akun Anda untuk menyimpan urutan rekening bank.",
                confirmLabel: "Konfirmasi & Simpan",
                onCancel: () => setAccounts(previous),
            }
        );
    };

    const moveAccount = (fromIndex, toIndex) => {
        if (toIndex < 0 || toIndex >= accounts.length) return;
        const next = [...accounts];
        const [moved] = next.splice(fromIndex, 1);
        next.splice(toIndex, 0, moved);
        proposeOrder(next);
    };

    const handleDragStart = (event, bank) => {
        setDraggedId(bank.id);
        event.dataTransfer.effectAllowed = "move";
        event.dataTransfer.setData("text/plain", String(bank.id));
    };

    const handleDragOver = (event, bank) => {
        if (draggedId === null || draggedId === bank.id) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = "move";
        const rect = event.currentTarget.getBoundingClientRect();
        const position =
            event.clientY < rect.top + rect.height / 2 ? "before" : "after";
        setDropTarget((previous) =>
            previous?.id === bank.id && previous?.position === position
                ? previous
                : { id: bank.id, position },
        );
    };

    const handleDrop = (event, bank) => {
        event.preventDefault();
        const fromIndex = accounts.findIndex((item) => item.id === draggedId);
        const targetIndex = accounts.findIndex((item) => item.id === bank.id);
        const position = dropTarget?.id === bank.id ? dropTarget.position : "before";
        setDraggedId(null);
        setDropTarget(null);
        if (fromIndex === -1 || targetIndex === -1 || fromIndex === targetIndex) return;

        let toIndex = position === "after" ? targetIndex + 1 : targetIndex;
        if (fromIndex < toIndex) toIndex -= 1;
        moveAccount(fromIndex, toIndex);
    };

    const handleDragEnd = () => {
        setDraggedId(null);
        setDropTarget(null);
    };

    // Fallback aksesibel: fokus ke ikon grip lalu tombol panah atas/bawah.
    const handleGripKeyDown = (event, index) => {
        if (event.key === "ArrowUp") {
            event.preventDefault();
            moveAccount(index, index - 1);
        } else if (event.key === "ArrowDown") {
            event.preventDefault();
            moveAccount(index, index + 1);
        }
    };


    return (
        <>
            <Head title="Pengaturan Rekening Bank" />

            <PageHeader
                className="mb-6"
                title="Rekening Bank"
                description="Kelola rekening bank untuk pembayaran transfer"
            />

            <div className="max-w-3xl space-y-6">
                <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                    <div className="p-4 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between">
                        <div>
                            <h3 className="font-semibold text-slate-800 dark:text-white">
                                Daftar Rekening ({accounts.length})
                            </h3>
                            {canReorder && (
                                <p className="text-xs text-slate-500 dark:text-slate-400">
                                    Seret ikon grip untuk mengubah urutan rekening.
                                </p>
                            )}
                        </div>
                        {canUpdatePaymentSettings && (
                            <Link
                                href={route("settings.bank-accounts.create")}
                                className={buttonStyles({ size: "sm" })}
                            >
                                <IconPlus size={18} />
                                Tambah Bank
                            </Link>
                        )}
                    </div>

                    {accounts.length > 0 ? (
                        <div className="divide-y divide-slate-200 dark:divide-slate-800">
                            {accounts.map((bank, index) => (
                                <div
                                    key={bank.id}
                                    data-bank-id={bank.id}
                                    onDragOver={
                                        canReorder
                                            ? (event) => handleDragOver(event, bank)
                                            : undefined
                                    }
                                    onDrop={
                                        canReorder
                                            ? (event) => handleDrop(event, bank)
                                            : undefined
                                    }
                                    className={`p-4 flex items-center gap-4 ${
                                        draggedId === bank.id
                                            ? "opacity-40"
                                            : !bank.is_active
                                              ? "opacity-50"
                                              : ""
                                    } ${
                                        dropTarget?.id === bank.id &&
                                        draggedId !== bank.id
                                            ? dropTarget.position === "before"
                                                ? "shadow-[inset_0_2px_0_0_#4f46e5]"
                                                : "shadow-[inset_0_-2px_0_0_#4f46e5]"
                                            : ""
                                    }`}
                                >
                                    {canReorder ? (
                                        <IconButton
                                            label={`Seret untuk mengurutkan ${bank.bank_name}, atau gunakan tombol panah atas dan bawah`}
                                            variant="ghost"
                                            size="sm"
                                            draggable
                                            onDragStart={(event) =>
                                                handleDragStart(event, bank)
                                            }
                                            onDragEnd={handleDragEnd}
                                            onKeyDown={(event) =>
                                                handleGripKeyDown(event, index)
                                            }
                                            title="Seret untuk mengubah urutan"
                                            className="text-slate-400 cursor-grab active:cursor-grabbing"
                                        >
                                            <IconGripVertical size={20} />
                                        </IconButton>
                                    ) : (
                                        <div className="text-slate-400">
                                            <IconGripVertical size={20} />
                                        </div>
                                    )}
                                    <div className="w-12 h-12 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center overflow-hidden">
                                        {bank.logo_url ? (
                                            <img
                                                src={bank.logo_url}
                                                alt={bank.bank_name}
                                                className="max-w-full max-h-full object-contain"
                                            />
                                        ) : (
                                            <IconBuildingBank
                                                size={24}
                                                className="text-slate-500"
                                            />
                                        )}
                                    </div>
                                    <div className="flex-1">
                                        <p className="font-semibold text-slate-800 dark:text-white">
                                            {bank.bank_name}
                                        </p>
                                        <p className="text-sm text-slate-500 dark:text-slate-400">
                                            {bank.account_number} • {bank.account_name}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        {canUpdatePaymentSettings && (
                                            <>
                                                <Switch
                                                    checked={bank.is_active}
                                                    onChange={() => handleToggle(bank)}
                                                    label={bank.is_active ? "Aktif" : "Nonaktif"}
                                                />
                                                <Link
                                                    href={route("settings.bank-accounts.edit", bank.id)}
                                                    aria-label={`Edit ${bank.bank_name}`}
                                                    className={buttonStyles({ variant: "ghost", size: "sm", iconOnly: true })}
                                                >
                                                    <IconPencil size={18} />
                                                </Link>
                                                <IconButton
                                                    label={`Hapus ${bank.bank_name}`}
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() => setConfirming(bank)}
                                                    className="text-danger-500 hover:bg-danger-50 dark:hover:bg-danger-900/20"
                                                >
                                                    <IconTrash size={18} />
                                                </IconButton>
                                            </>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="p-8 text-center">
                            <IconBuildingBank
                                size={48}
                                className="mx-auto text-slate-300 dark:text-slate-600 mb-3"
                            />
                            <p className="text-slate-500 dark:text-slate-400">
                                Belum ada rekening bank
                            </p>
                        </div>
                    )}
                </div>

                <ConfirmDialog
                    open={Boolean(confirming)}
                    onClose={() => setConfirming(null)}
                    onConfirm={handleDelete}
                    title="Hapus Rekening"
                    description={`Hapus rekening ${confirming?.bank_name}?`}
                />

                {passwordConfirmDialog}
            </div>
        </>
    );
}

BankAccounts.layout = (page) => <DashboardLayout children={page} />;
