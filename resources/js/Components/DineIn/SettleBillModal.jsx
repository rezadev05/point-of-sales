import { useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import Modal from "@/Components/UI/Modal";
import Button from "@/Components/UI/Button";
import Checkbox from "@/Components/UI/Checkbox";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import DateInput from "@/Components/UI/DateInput";
import Label from "@/Components/UI/Label";
import Select from "@/Components/UI/Select";
import NumpadModal from "@/Components/POS/NumpadModal";
import toast from "react-hot-toast";
import { formatCurrency } from "@/Utils/format";

export default function SettleBillModal({
    show,
    bill,
    customers = [],
    paymentGateways = [],
    bankAccounts = [],
    transactionFields = [],
    defaultPaymentGateway = "cash",
    onClose,
}) {
    const [customerId, setCustomerId] = useState("");
    const [voucherId, setVoucherId] = useState("");
    const [discount, setDiscount] = useState("");
    const [redeemPoints, setRedeemPoints] = useState("");
    const [paymentMethod, setPaymentMethod] = useState(defaultPaymentGateway);
    const [cash, setCash] = useState("");
    const [bankAccountId, setBankAccountId] = useState("");
    const [payLater, setPayLater] = useState(false);
    const [dueDate, setDueDate] = useState("");
    const [splitMode, setSplitMode] = useState(false);
    const [tenders, setTenders] = useState([
        { method: "cash", amount: "", cash_received: "", bank_account_id: "" },
        { method: "bank_transfer", amount: "", cash_received: "", bank_account_id: "" },
    ]);
    const [fieldInputs, setFieldInputs] = useState({});
    const [numpadOpen, setNumpadOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    const customer = customers.find((candidate) => String(candidate.id) === String(customerId));
    const vouchers = customer?.vouchers ?? [];
    const subtotal = Number(bill?.subtotal ?? 0);
    const manualDiscount = Math.max(0, Number(discount || 0));
    const pointsDiscount = Math.max(0, Number(redeemPoints || 0)) * 100;
    const setFieldInput = (fieldId, patch) =>
        setFieldInputs((prev) => ({
            ...prev,
            [fieldId]: { mode: "nominal", value: "", ...(prev[fieldId] ?? {}), ...patch },
        }));
    const fieldsPayload = transactionFields
        .map((field) => {
            const input = fieldInputs[field.id] ?? {};
            return {
                id: field.id,
                mode: input.mode ?? field.default_mode ?? "nominal",
                value: Number(input.value) || 0,
            };
        })
        .filter((field) => field.value > 0);
    // Estimasi mengikuti urutan server: pengurang berurutan, lalu penambah
    // (persen penambah dari sisa setelah pengurang). Pajak otomatis tidak
    // masuk estimasi, sama seperti sebelumnya; total final dari server.
    const afterExisting = Math.max(0, subtotal - manualDiscount - pointsDiscount);
    let remaining = afterExisting;
    for (const field of transactionFields.filter((f) => f.type === "subtract")) {
        const entry = fieldsPayload.find((f) => f.id === field.id);
        if (!entry) continue;
        const amount = entry.mode === "percent"
            ? Math.floor((remaining * entry.value) / 100)
            : Math.floor(entry.value);
        remaining -= Math.min(amount, remaining);
    }
    const additiveBase = remaining;
    let additiveTotal = 0;
    for (const field of transactionFields.filter((f) => f.type === "add")) {
        const entry = fieldsPayload.find((f) => f.id === field.id);
        if (!entry) continue;
        additiveTotal += entry.mode === "percent"
            ? Math.floor((additiveBase * entry.value) / 100)
            : Math.floor(entry.value);
    }
    const estimatedTotal = Math.max(0, remaining + additiveTotal);
    const cashValue = Number(cash || 0);
    const change = Math.max(0, cashValue - estimatedTotal);
    const activeTenders = tenders.filter((tender) => tender.method && Number(tender.amount) > 0);

    const paymentOptions = useMemo(() => {
        const gateways = (paymentGateways ?? []).filter(
            (gateway) => gateway?.value && gateway.value.toLowerCase() !== "cash"
        );
        return [
            { value: "cash", label: "Tunai" },
            ...gateways.map((gateway) => ({ value: gateway.value, label: gateway.label ?? gateway.value })),
        ];
    }, [paymentGateways]);

    const updateTender = (index, patch) => {
        setTenders((current) =>
            current.map((tender, position) => (position === index ? { ...tender, ...patch } : tender))
        );
    };

    const submit = () => {
        if (!bill) return;
        const activeItems = (bill.items ?? []).filter((item) => !item.voided_at);
        if (activeItems.length === 0) {
            toast.error("Meja belum memiliki item.");
            return;
        }
        if (payLater && (!customerId || !dueDate)) {
            toast.error("Nota barang memerlukan pelanggan dan jatuh tempo.");
            return;
        }
        if (!payLater && !splitMode && paymentMethod === "cash" && cashValue < estimatedTotal) {
            toast.error("Uang tunai kurang dari total.");
            return;
        }

        setSubmitting(true);
        router.post(
            route("dine-bills.settle", bill.id),
            {
                customer_id: customerId || null,
                customer_voucher_id: voucherId || null,
                discount: manualDiscount,
                fields: fieldsPayload,
                redeem_points: Number(redeemPoints || 0),
                pay_later: payLater,
                due_date: payLater ? dueDate : null,
                cash: splitMode ? estimatedTotal : cashValue,
                payment_gateway: splitMode || payLater ? null : (paymentMethod === "cash" ? null : paymentMethod),
                bank_account_id: bankAccountId || null,
                tenders: splitMode
                    ? activeTenders.map((tender) => ({
                          method: tender.method,
                          amount: Number(tender.amount),
                          cash_received:
                              tender.method === "cash" ? Number(tender.cash_received || tender.amount) : null,
                          bank_account_id:
                              tender.method === "bank_transfer" ? tender.bank_account_id || null : null,
                      }))
                    : null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSubmitting(false);
                    onClose();
                },
                onError: (errors) => {
                    setSubmitting(false);
                    // Tampilkan alasan penolakan server apa adanya (mis.
                    // "Bill tidak memiliki item aktif."), bukan pesan
                    // generik yang membuat pengguna tidak tahu sebabnya.
                    const firstError = errors?.bill ?? Object.values(errors ?? {})[0];
                    toast.error(
                        (Array.isArray(firstError) ? firstError[0] : firstError) ??
                            "Gagal membayar bill."
                    );
                },
            }
        );
    };

    return (
        <>
            <Modal open={show} onClose={onClose} title={`Bayar Bill ${bill?.sequence ?? ""}`} size="lg">
                <div className="space-y-4">
                    <div className="rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-800">
                        <div className="flex justify-between">
                            <span>Subtotal</span>
                            <span>{formatCurrency(subtotal)}</span>
                        </div>
                        <div className="flex justify-between">
                            <span>Diskon</span>
                            <span>- {formatCurrency(manualDiscount + pointsDiscount)}</span>
                        </div>
                        <div className="mt-1 flex justify-between font-bold">
                            <span>Estimasi Total</span>
                            <span>{formatCurrency(estimatedTotal)}</span>
                        </div>
                    </div>

                    <Field label="Pelanggan">
                        <Select
                            value={customerId}
                            onChange={(event) => {
                                setCustomerId(event.target.value);
                                setVoucherId("");
                                setRedeemPoints("");
                            }}
                        >
                            <option value="">Umum</option>
                            {customers.map((candidate) => (
                                <option key={candidate.id} value={candidate.id}>
                                    {candidate.name}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    {customer?.is_loyalty_member && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label={`Poin (${customer.loyalty_points ?? 0})`}>
                                <Input
                                    type="number"
                                    min="0"
                                    value={redeemPoints}
                                    onChange={(event) => setRedeemPoints(event.target.value)}
                                />
                            </Field>
                            <Field label="Voucher">
                                <Select
                                    value={voucherId}
                                    onChange={(event) => setVoucherId(event.target.value)}
                                >
                                    <option value="">Tanpa voucher</option>
                                    {vouchers.map((voucher) => (
                                        <option key={voucher.id} value={voucher.id}>
                                            {voucher.code} - {voucher.name}
                                        </option>
                                    ))}
                                </Select>
                            </Field>
                        </div>
                    )}

                    <Field label="Diskon Manual (Rp)">
                        <Input
                            type="number"
                            min="0"
                            value={discount}
                            onChange={(event) => setDiscount(event.target.value)}
                        />
                    </Field>

                    {transactionFields.map((field) => {
                        const input = fieldInputs[field.id] ?? {};
                        const mode = input.mode ?? field.default_mode ?? "nominal";
                        return (
                            <Field
                                key={field.id}
                                label={`${field.name} (${field.type === "add" ? "+" : "-"})`}
                            >
                                <div className="flex gap-2">
                                    <Input
                                        type="text"
                                        inputMode="decimal"
                                        value={input.value ?? ""}
                                        onChange={(event) =>
                                            setFieldInput(field.id, {
                                                mode,
                                                value: event.target.value.replace(/[^\d.]/g, ""),
                                            })
                                        }
                                        placeholder="0"
                                    />
                                    {field.value_mode === "both" ? (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={() =>
                                                setFieldInput(field.id, {
                                                    mode: mode === "nominal" ? "percent" : "nominal",
                                                })
                                            }
                                            className="h-10 shrink-0 rounded-xl border border-slate-200 dark:border-slate-700 px-3 text-sm font-semibold"
                                            aria-label={`Mode ${field.name}`}
                                        >
                                            {mode === "nominal" ? "Rp" : "%"}
                                        </Button>
                                    ) : (
                                        <span className="flex h-10 shrink-0 items-center rounded-xl border border-slate-200 dark:border-slate-700 px-3 text-sm font-semibold text-slate-500">
                                            {field.value_mode === "percent" ? "%" : "Rp"}
                                        </span>
                                    )}
                                </div>
                            </Field>
                        );
                    })}

                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={payLater}
                            onChange={(event) => setPayLater(event.target.checked)}
                        />
                        Bayar belakangan (nota barang)
                    </label>

                    {payLater && (
                        <Field label="Jatuh Tempo">
                            <DateInput
                                
                                value={dueDate}
                                onChange={(event) => setDueDate(event.target.value)}
                            />
                        </Field>
                    )}

                    {!payLater && (
                        <>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={splitMode}
                                    onChange={(event) => setSplitMode(event.target.checked)}
                                />
                                Split pembayaran (maks 2)
                            </label>

                            {!splitMode ? (
                                <>
                                    <Field label="Metode">
                                        <Select
                                            value={paymentMethod}
                                            onChange={(event) => setPaymentMethod(event.target.value)}
                                        >
                                            {paymentOptions.map((option) => (
                                                <option key={option.value} value={option.value}>
                                                    {option.label}
                                                </option>
                                            ))}
                                        </Select>
                                    </Field>

                                    {paymentMethod === "cash" ? (
                                        <div>
                                            <Label>Uang Tunai</Label>
                                            <Button
                                                variant="secondary"
                                                fullWidth
                                                onClick={() => setNumpadOpen(true)}
                                                className="mt-1 !h-auto justify-start px-3 py-3 text-lg font-semibold"
                                            >
                                                {formatCurrency(cashValue)}
                                            </Button>
                                            <p className="mt-1 text-xs text-slate-500">
                                                Kembalian: {formatCurrency(change)}
                                            </p>
                                        </div>
                                    ) : paymentMethod === "bank_transfer" ? (
                                        <Field label="Rekening Tujuan">
                                            <Select
                                                value={bankAccountId}
                                                onChange={(event) => setBankAccountId(event.target.value)}
                                            >
                                                <option value="">Pilih rekening</option>
                                                {bankAccounts.map((bank) => (
                                                    <option key={bank.id} value={bank.id}>
                                                        {bank.bank_name} - {bank.account_number}
                                                    </option>
                                                ))}
                                            </Select>
                                        </Field>
                                    ) : null}
                                </>
                            ) : (
                                <div className="space-y-3">
                                    {tenders.map((tender, index) => (
                                        <div
                                            key={index}
                                            className="grid gap-2 rounded-xl border border-slate-200 p-3 dark:border-slate-700 sm:grid-cols-3"
                                        >
                                            <Select
                                                value={tender.method}
                                                onChange={(event) => updateTender(index, { method: event.target.value })}
                                                aria-label="Metode pembayaran"
                                            >
                                                {paymentOptions.map((option) => (
                                                    <option key={option.value} value={option.value}>
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </Select>
                                            <Input
                                                type="number"
                                                placeholder="Nominal"
                                                aria-label="Nominal pembayaran"
                                                value={tender.amount}
                                                onChange={(event) => updateTender(index, { amount: event.target.value })}
                                            />
                                            {tender.method === "bank_transfer" ? (
                                                <Select
                                                    value={tender.bank_account_id}
                                                    onChange={(event) =>
                                                        updateTender(index, { bank_account_id: event.target.value })
                                                    }
                                                    aria-label="Rekening pembayaran"
                                                >
                                                    <option value="">Rekening</option>
                                                    {bankAccounts.map((bank) => (
                                                        <option key={bank.id} value={bank.id}>
                                                            {bank.bank_name}
                                                        </option>
                                                    ))}
                                                </Select>
                                            ) : (
                                                <Input
                                                    type="number"
                                                    placeholder="Uang diterima"
                                                    aria-label="Uang diterima"
                                                    value={tender.cash_received}
                                                    onChange={(event) =>
                                                        updateTender(index, { cash_received: event.target.value })
                                                    }
                                                />
                                            )}
                                        </div>
                                    ))}
                                    <p className="text-xs text-slate-500">
                                        Total tender: {formatCurrency(activeTenders.reduce((sum, tender) => sum + Number(tender.amount || 0), 0))}
                                    </p>
                                </div>
                            )}
                        </>
                    )}

                    <div className="flex justify-end gap-3 pt-2">
                        <Button variant="secondary" onClick={onClose}>
                            Batal
                        </Button>
                        <Button onClick={submit} loading={submitting}>
                            Bayar
                        </Button>
                    </div>
                </div>
            </Modal>

            <NumpadModal
                isOpen={numpadOpen}
                onClose={() => setNumpadOpen(false)}
                onConfirm={(value) => setCash(String(value))}
                title="Uang Tunai"
                initialValue={cashValue}
                isCurrency
            />
        </>
    );
}
