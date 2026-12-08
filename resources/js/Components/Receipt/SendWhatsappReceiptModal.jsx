import { IconBrandWhatsapp, IconCheck } from "@tabler/icons-react";
import Modal from "@/Components/UI/Modal";
import Button from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";

/**
 * Kirim manual struk 58mm ke WhatsApp pelanggan. Nomor awal dari data
 * pelanggan; bila kosong, kasir mengisi nomor tujuan saat itu juga.
 */
export default function SendWhatsappReceiptModal({
    open,
    transaction,
    target,
    setTarget,
    isSending,
    result,
    onClose,
    onSend,
}) {
    if (!open || !transaction) return null;

    return (
        <div className="print:hidden">
            <Modal
                open={open}
                onClose={() => {
                    if (isSending) return;
                    onClose();
                }}
                className="print:hidden"
                title={
                    <span className="flex items-center gap-2">
                        <IconBrandWhatsapp size={20} />
                        Kirim Struk ke WhatsApp
                    </span>
                }
                description={`Struk 58mm transaksi ${transaction.invoice}`}
                size="md"
                footer={
                    <div className="flex w-full gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                            disabled={isSending}
                            className="flex-1 px-4 py-3 !h-auto rounded-xl text-slate-700 dark:text-slate-300 font-medium hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors disabled:opacity-50"
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            loading={isSending}
                            onClick={onSend}
                            className="flex-1 px-4 py-3 !h-auto rounded-xl !bg-success-500 hover:!bg-success-600 text-white font-medium transition-colors disabled:opacity-50"
                        >
                            {isSending ? (
                                "Mengirim..."
                            ) : (
                                <>
                                    <IconCheck size={18} />
                                    Kirim Struk 58mm
                                </>
                            )}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-4">
                    <Field
                        label="Nomor WhatsApp Pelanggan"
                        hint={
                            transaction.customer?.no_telp
                                ? `Nomor tersimpan: ${String(transaction.customer.no_telp)}. Bisa diganti untuk pengiriman ini saja.`
                                : "Pelanggan belum punya nomor tersimpan, isi nomor tujuan di sini."
                        }
                    >
                        <Input
                            type="text"
                            inputMode="tel"
                            value={target === null || target === undefined ? "" : String(target)}
                            onChange={(e) => setTarget(e.target.value)}
                            placeholder="0812xxxxxxx"
                            className="h-11"
                        />
                    </Field>

                    {result && (
                        <div
                            className={`rounded-xl border px-4 py-3 text-sm ${
                                result.status
                                    ? "border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300"
                                    : "border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-300"
                            }`}
                        >
                            {result.message}
                        </div>
                    )}
                </div>
            </Modal>
        </div>
    );
}
