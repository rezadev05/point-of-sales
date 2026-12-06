import { useEffect, useRef, useState } from "react";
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
import Button, { IconButton, buttonStyles } from "@/Components/UI/Button";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Modal from "@/Components/UI/Modal";
import PageHeader from "@/Components/UI/PageHeader";
import Switch from "@/Components/UI/Switch";
import { post } from "@/Services/http";

export default function BankAccounts({ bankAccounts = [] }) {
    const { flash } = usePage().props;
    const { can } = useAuthorization();
    const [confirming, setConfirming] = useState(null);
    const [accounts, setAccounts] = useState(bankAccounts);
    const [draggedId, setDraggedId] = useState(null);
    const [dropTarget, setDropTarget] = useState(null);
    // Urutan baru yang menunggu konfirmasi password: { order, previous }.
    const [pendingOrder, setPendingOrder] = useState(null);
    const [password, setPassword] = useState("");
    const [passwordError, setPasswordError] = useState(null);
    const [processing, setProcessing] = useState(false);
    const passwordInputRef = useRef(null);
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
        router.delete(route("settings.bank-accounts.destroy", confirming.id));
        setConfirming(null);
    };

    const handleToggle = (bank) => {
        router.patch(route("settings.bank-accounts.toggle", bank.id));
    };

    // Tampilkan urutan baru lalu minta konfirmasi password lewat dialog di
    // halaman ini. Urutan + password dikirim sekali saat dialog
    // dikonfirmasi, jadi tidak ada redirect confirm password yang membuang
    // payload urutan.
    const proposeOrder = (nextAccounts) => {
        const order = nextAccounts.map((bank) => bank.id);
        if (order.every((id, index) => id === accounts[index]?.id)) return;

        setAccounts(nextAccounts);
        setPendingOrder({ order, previous: accounts });
        setPassword("");
        setPasswordError(null);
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

    const cancelPendingOrder = () => {
        if (processing) return;
        if (pendingOrder) setAccounts(pendingOrder.previous);
        setPendingOrder(null);
        setPassword("");
        setPasswordError(null);
    };

    const handleConfirmPassword = async (event) => {
        event.preventDefault();
        if (!pendingOrder || processing) return;
        setProcessing(true);
        setPasswordError(null);

        try {
            await post(route("settings.bank-accounts.order"), {
                order: pendingOrder.order,
                current_password: password,
            });
            const byId = new Map(
                pendingOrder.previous.map((bank) => [bank.id, bank]),
            );
            setAccounts(pendingOrder.order.map((id) => byId.get(id)));
            setPendingOrder(null);
            setPassword("");
            toast.success("Urutan rekening bank berhasil disimpan.");
        } catch (error) {
            // Gagal/password salah: kembalikan urutan semula, error tampil
            // di dialog yang tetap terbuka untuk coba lagi.
            setAccounts(pendingOrder.previous);
            setPassword("");
            setPasswordError(
                error?.errors?.current_password?.[0] ??
                    error?.errors?.order?.[0] ??
                    "Urutan rekening gagal disimpan. Coba lagi.",
            );
        } finally {
            setProcessing(false);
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

                <Modal
                    open={Boolean(pendingOrder)}
                    onClose={cancelPendingOrder}
                    title="Konfirmasi Password"
                    description="Masukkan password akun Anda untuk menyimpan urutan rekening bank."
                    size="sm"
                    initialFocus={passwordInputRef}
                >
                    <form onSubmit={handleConfirmPassword} className="space-y-4">
                        <Field
                            label="Password"
                            error={passwordError}
                            required
                        >
                            <Input
                                ref={passwordInputRef}
                                type="password"
                                autoComplete="current-password"
                                value={password}
                                onChange={(event) =>
                                    setPassword(event.target.value)
                                }
                                placeholder="Password akun Anda"
                                disabled={processing}
                            />
                        </Field>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={cancelPendingOrder}
                                disabled={processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={processing || !password}
                                loading={processing}
                            >
                                {processing
                                    ? "Menyimpan..."
                                    : "Konfirmasi & Simpan"}
                            </Button>
                        </div>
                    </form>
                </Modal>
            </div>
        </>
    );
}

BankAccounts.layout = (page) => <DashboardLayout children={page} />;
