import { useEffect, useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import PasswordConfirmDialog from "@/Components/UI/PasswordConfirmDialog";

const FRESH_MS = 30 * 60 * 1000;

/**
 * Hook popup konfirmasi password bersama.
 *
 * Pakai confirmWithPassword(action, options) saat user menjalankan aksi
 * sensitif. Dialog password muncul di halaman yang sama; saat
 * dikonfirmasi, action(password, makeCallbacks) dijalankan sekali.
 *
 * Sesi konfirmasi bertahan 30 menit: setelah password benar sekali,
 * server mencatatnya di sesi dan shared prop security.stepUpFreshUntil
 * memberi tahu UI sampai kapan sesi berlaku. Selama masih berlaku aksi
 * berikutnya langsung jalan tanpa popup (password dikirim kosong).
 * Bila sesi ternyata sudah kedaluwarsa di server, error current_password
 * membuka popup dengan aksi yang sama, jadi isian tidak hilang.
 *
 * - Aksi Inertia: sebarkan makeCallbacks(extra) ke opsi request.
 *   Password salah -> error tampil di dialog, dialog tetap terbuka,
 *   isian form tidak hilang. Error field lain -> dialog ditutup supaya
 *   pesan di form terlihat. Sukses -> dialog ditutup.
 * - Aksi async (promise): resolve menutup dialog; reject dengan
 *   error.errors.current_password menampilkan error di dialog.
 * - Batal: options.onCancel dipanggil, tidak ada request yang dikirim.
 */
export function usePasswordConfirm() {
    const { security } = usePage().props;
    const [pending, setPending] = useState(null);
    const [error, setError] = useState("");
    const [processing, setProcessing] = useState(false);
    const [freshUntil, setFreshUntil] = useState(
        () => security?.stepUpFreshUntil ?? null,
    );
    const pendingRef = useRef(null);

    useEffect(() => {
        if (security?.stepUpFreshUntil) {
            setFreshUntil(security.stepUpFreshUntil);
        }
    }, [security?.stepUpFreshUntil]);

    const isFresh = () =>
        freshUntil !== null && new Date(freshUntil).getTime() > Date.now();

    const close = () => {
        pendingRef.current = null;
        setPending(null);
        setError("");
        setProcessing(false);
    };

    const openDialog = (message = "") => {
        setError(message);
        setProcessing(false);
        setPending(pendingRef.current);
    };

    const markFresh = () =>
        setFreshUntil(new Date(Date.now() + FRESH_MS).toISOString());

    const makeCallbacks = (extra = {}) => ({
        preserveScroll: true,
        ...extra,
        onSuccess: (...args) => {
            if (pendingRef.current?.withPassword) markFresh();
            close();
            extra.onSuccess?.(...args);
        },
        onError: (errors) => {
            const passwordError = errors?.current_password;
            if (passwordError) {
                // Password salah, atau sesi 30 menit kedaluwarsa di
                // tengah jalan: popup (tetap) terbuka dengan aksi yang
                // sama supaya user bisa memasukkan password tanpa
                // kehilangan isian.
                setFreshUntil(null);
                openDialog(
                    Array.isArray(passwordError)
                        ? passwordError[0]
                        : passwordError,
                );
            } else {
                close();
            }
            extra.onError?.(errors);
        },
        onFinish: (...args) => {
            setProcessing(false);
            extra.onFinish?.(...args);
        },
    });

    const runAction = async (password) => {
        const current = pendingRef.current;
        if (!current) return;
        current.withPassword = password !== "";
        setProcessing(true);
        setError("");

        try {
            const result = current.action(password, makeCallbacks);
            if (result && typeof result.then === "function") {
                await result;
                if (current.withPassword) markFresh();
                close();
            }
        } catch (caught) {
            const passwordError = caught?.errors?.current_password;
            if (passwordError) {
                setFreshUntil(null);
                openDialog(
                    Array.isArray(passwordError)
                        ? passwordError[0]
                        : passwordError,
                );
            } else if (caught?.errors) {
                const firstError = Object.values(caught.errors).flat()[0];
                openDialog(firstError || "Aksi gagal. Coba lagi.");
            } else {
                openDialog("Aksi gagal. Coba lagi.");
            }
            current.onError?.(caught);
            setProcessing(false);
        }
    };

    const confirmWithPassword = (action, options = {}) => {
        const next = { action, ...options, withPassword: false };
        pendingRef.current = next;
        setError("");
        setProcessing(false);

        if (isFresh()) {
            // Sesi konfirmasi 30 menit masih berlaku: langsung jalan
            // tanpa popup.
            runAction("");
            return;
        }

        setPending(next);
    };

    const handleCancel = () => {
        if (processing) return;
        const onCancel = pendingRef.current?.onCancel;
        close();
        onCancel?.();
    };

    const handleConfirm = (password) => {
        if (!pendingRef.current || processing) return;
        runAction(password);
    };

    const passwordConfirmDialog = (
        <PasswordConfirmDialog
            open={Boolean(pending)}
            onClose={handleCancel}
            onConfirm={handleConfirm}
            processing={processing}
            error={error}
            description={pending?.description}
            confirmLabel={pending?.confirmLabel}
        />
    );

    return { confirmWithPassword, passwordConfirmDialog };
}
