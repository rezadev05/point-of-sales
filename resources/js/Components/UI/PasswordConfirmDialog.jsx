import { useEffect, useRef, useState } from "react";
import Button from "./Button";
import Field from "./Field";
import Input from "./Input";
import Modal from "./Modal";

/**
 * Popup dialog konfirmasi password bersama untuk semua aksi web sensitif.
 *
 * Password hanya hidup di state dialog ini: dikosongkan saat dialog
 * ditutup, saat error password tampil, dan setelah konfirmasi dikirim.
 * Parent menjalankan aksi lewat onConfirm(password).
 */
export default function PasswordConfirmDialog({
    open,
    onClose,
    onConfirm,
    processing = false,
    error = "",
    description = "Masukkan password akun Anda untuk melanjutkan aksi ini.",
    confirmLabel = "Konfirmasi",
}) {
    const [password, setPassword] = useState("");
    const passwordInputRef = useRef(null);

    // Kosongkan password setiap dialog dibuka/ditutup dan saat error
    // password baru tampil, supaya tidak tertinggal di form mana pun.
    useEffect(() => {
        setPassword("");
    }, [open, error]);

    const handleClose = () => {
        if (processing) return;
        setPassword("");
        onClose?.();
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        if (processing || !password) return;
        onConfirm?.(password);
        setPassword("");
    };

    return (
        <Modal
            open={open}
            onClose={handleClose}
            title="Konfirmasi Password"
            description={description}
            size="sm"
            initialFocus={passwordInputRef}
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                <Field label="Password" error={error || undefined} required>
                    <Input
                        ref={passwordInputRef}
                        type="password"
                        autoComplete="current-password"
                        value={password}
                        onChange={(event) => setPassword(event.target.value)}
                        placeholder="Password akun Anda"
                        disabled={processing}
                    />
                </Field>
                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={handleClose}
                        disabled={processing}
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        disabled={processing || !password}
                        loading={processing}
                    >
                        {processing ? "Memproses..." : confirmLabel}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}
