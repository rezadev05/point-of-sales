import { useCallback, useEffect, useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import { formatCurrency } from "@/Utils/format";
import { queueTransaction } from "@/Utils/offlineDb";
import { normalizeQuickCashNominals } from "../posMath";

const emptyTender = {
    method: "",
    amount: "",
    cash_received: "",
    bank_account_id: null,
};

export default function usePosCheckout({
    carts,
    selectedCustomer,
    setSelectedCustomer,
    payable,
    discount,
    setDiscountInput,
    redeemPointsInput,
    setRedeemPointsInput,
    shipping,
    setShippingInput,
    selectedVoucherId,
    setSelectedVoucherId,
    fieldsPayload = [],
    setFieldInputs,
    defaultPaymentGateway,
    paymentGateways,
    offlineScopeKey,
    refreshPendingCount,
    initialPricingPreview,
    setActivePricingPreview,
    quickCashNominals: adminQuickCashNominals = [],
}) {
    const [cashInput, setCashInput] = useState("");
    const [orderType, setOrderType] = useState("in_store");
    const [orderNote, setOrderNote] = useState("");
    const [paymentMethod, setPaymentMethod] = useState(
        defaultPaymentGateway ?? "cash"
    );
    const [selectedDineTable, setSelectedDineTable] = useState(null);
    const [selectedDineBillId, setSelectedDineBillId] = useState(null);
    const [payLater, setPayLater] = useState(false);
    const [dueDate, setDueDate] = useState("");
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [selectedBankAccount, setSelectedBankAccount] = useState(null);
    const [splitMode, setSplitMode] = useState(false);
    const [splitTenders, setSplitTenders] = useState([{ ...emptyTender }, { ...emptyTender }]);

    useEffect(() => {
        setPaymentMethod(defaultPaymentGateway ?? "cash");
    }, [defaultPaymentGateway]);

    const paymentOptions = useMemo(() => {
        const options = Array.isArray(paymentGateways)
            ? paymentGateways.filter(
                  (gateway) =>
                      gateway?.value && gateway.value.toLowerCase() !== "cash"
              )
            : [];

        return [
            {
                value: "cash",
                label: "Tunai",
                description: "Pembayaran tunai langsung di kasir.",
            },
            ...options,
        ];
    }, [paymentGateways]);

    const isCashPayment = !payLater && !splitMode && paymentMethod === "cash";
    const isDelivery = orderType === "delivery";
    const cash = useMemo(
        () => (isCashPayment ? Math.max(0, Number(cashInput) || 0) : payable),
        [cashInput, isCashPayment, payable]
    );
    // Nominal cepat hanya dari admin; tidak diturunkan dari total dan
    // uang pas tidak terisi otomatis (hanya lewat tombol "Uang Pas").
    const quickCashNominals = useMemo(
        () => normalizeQuickCashNominals(adminQuickCashNominals),
        [adminQuickCashNominals]
    );

    const activeSplitTenders = useMemo(
        () => splitTenders.filter((t) => t.method && Number(t.amount) > 0),
        [splitTenders]
    );
    const splitTotal = useMemo(
        () => activeSplitTenders.reduce((sum, t) => sum + Number(t.amount || 0), 0),
        [activeSplitTenders]
    );
    const splitRemaining = payable - splitTotal;
    const updateSplitTender = (index, patch) =>
        setSplitTenders((prev) =>
            prev.map((tender, i) =>
                i === index ? { ...tender, ...patch } : tender
            )
        );
    const resetSplitTenders = useCallback(() => {
        setSplitMode(false);
        setSplitTenders([{ ...emptyTender }, { ...emptyTender }]);
    }, []);

    const toggleSplit = () => {
        if (splitMode) {
            resetSplitTenders();
        } else {
            setSplitMode(true);
            setSplitTenders([
                { ...emptyTender, method: "cash" },
                { ...emptyTender },
            ]);
        }
    };

    const handleOrderTypeChange = (value) => {
        setOrderType(value);

        if (value !== "delivery") {
            setShippingInput("");
        }
    };

    const handleSubmitTransaction = useCallback(() => {
        if (carts.length === 0) {
            toast.error("Keranjang masih kosong");
            return;
        }

        if (payLater && !selectedCustomer?.id) {
            toast.error("Nota barang memerlukan pelanggan");
            return;
        }

        if (payLater && !dueDate) {
            toast.error("Isi tanggal jatuh tempo untuk nota barang");
            return;
        }

        if (!payLater && isCashPayment && cash < payable) {
            toast.error("Jumlah pembayaran kurang dari total");
            return;
        }

        const isBankTransfer = paymentMethod === "bank_transfer";
        if (!splitMode && isBankTransfer && !selectedBankAccount) {
            toast.error("Pilih rekening bank tujuan");
            return;
        }

        if (splitMode) {
            if (payLater) {
                toast.error("Pembayaran split tidak berlaku untuk nota barang");
                return;
            }
            if (activeSplitTenders.length < 2) {
                toast.error("Split pembayaran memerlukan 2 metode");
                return;
            }
            if (splitRemaining !== 0) {
                toast.error(
                    splitRemaining > 0
                        ? `Kurang ${formatCurrency(splitRemaining)} untuk melengkapi pembayaran`
                        : `Kelebihan ${formatCurrency(-splitRemaining)} dari total`
                );
                return;
            }
            const bankTender = activeSplitTenders.find(
                (t) => t.method === "bank_transfer"
            );
            if (bankTender && !bankTender.bank_account_id) {
                toast.error("Pilih rekening bank tujuan untuk tender transfer");
                return;
            }
            const cashTender = activeSplitTenders.find(
                (t) => t.method === "cash"
            );
            if (
                cashTender &&
                Number(cashTender.cash_received || 0) < Number(cashTender.amount)
            ) {
                toast.error("Uang tunai split kurang dari nominal tender");
                return;
            }
        }

        setIsSubmitting(true);

        if (!navigator.onLine && splitMode) {
            toast.error("Split pembayaran tidak tersedia saat offline");
            setIsSubmitting(false);
            return;
        }

        if (!navigator.onLine) {
            const payload = {
                client_uuid: crypto.randomUUID(),
                customer_id: selectedCustomer?.id ?? null,
                discount,
                redeem_points: Number(redeemPointsInput || 0),
                customer_voucher_id: selectedVoucherId || null,
                shipping_cost: shipping,
                fields: fieldsPayload,
                grand_total: payable,
                cash: isCashPayment ? cash : payable,
                payment_method: payLater
                    ? "pay_later"
                    : isCashPayment
                      ? "cash"
                      : isBankTransfer
                        ? "bank_transfer"
                        : paymentMethod,
                payment_gateway: null,
                pay_later: payLater,
                due_date: payLater ? dueDate : null,
                bank_account_id: isBankTransfer ? selectedBankAccount?.id : null,
                order_type: orderType,
                note: orderNote || null,
                items: carts.map((item) => ({
                    product_id: item.product_id,
                    unit_id: item.unit?.id ?? item.unit_id ?? null,
                    qty: Number(item.qty),
                    note: item.note || null,
                    modifiers: (item.modifiers || []).map((modifier) => ({
                        id: modifier.modifier_id ?? modifier.id,
                        qty: Math.max(1, Number(modifier.qty || 1)),
                    })),
                })),
            };
            queueTransaction(payload, offlineScopeKey).then(() => {
                refreshPendingCount();
                setActivePricingPreview(initialPricingPreview);
                toast.success("Transaksi disimpan offline. Akan dikirim saat online.");
            });
            setIsSubmitting(false);
            return;
        }

        router.post(
            route("transactions.store"),
            {
                customer_id: selectedCustomer?.id ?? null,
                discount,
                redeem_points: Number(redeemPointsInput || 0),
                customer_voucher_id: selectedVoucherId || null,
                shipping_cost: shipping,
                fields: fieldsPayload,
                grand_total: payable,
                cash: isCashPayment ? cash : payable,
                change: isCashPayment ? Math.max(cash - payable, 0) : 0,
                tenders: splitMode
                    ? activeSplitTenders.map((tender) => ({
                          method: tender.method,
                          amount: Number(tender.amount),
                          cash_received:
                              tender.method === "cash"
                                  ? Number(tender.cash_received || tender.amount)
                                  : null,
                          bank_account_id:
                              tender.method === "bank_transfer"
                                  ? tender.bank_account_id
                                  : null,
                      }))
                    : null,
                payment_gateway: splitMode
                    ? null
                    : payLater
                      ? null
                      : isCashPayment
                        ? null
                        : paymentMethod,
                bank_account_id: isBankTransfer
                    ? selectedBankAccount?.id
                    : null,
                pay_later: payLater,
                due_date: dueDate,
                order_type: orderType,
                note: orderNote || null,
            },
            {
                onSuccess: (page) => {
                    // Redirect kembali ke POS (mis. gateway/rekening
                    // ditolak server) juga memicu onSuccess Inertia,
                    // padahal transaksi tidak tersimpan. Sukses hanya
                    // bila server benar menyimpan dan membuka halaman
                    // struk transaksi tersebut; selain itu tampilkan
                    // error dan biarkan keranjang/input apa adanya.
                    const saved =
                        page?.component ===
                            "Dashboard/Transactions/Print" &&
                        page?.props?.transaction?.invoice;

                    if (!saved) {
                        setIsSubmitting(false);
                        toast.error(
                            page?.props?.flash?.error ||
                                "Gagal menyimpan transaksi"
                        );
                        return;
                    }

                    setDiscountInput("");
                    setRedeemPointsInput("");
                    setCashInput("");
                    setShippingInput("");
                    setSelectedCustomer(null);
                    setSelectedBankAccount(null);
                    resetSplitTenders();
                    setSelectedVoucherId("");
                    setFieldInputs?.({});
                    setPaymentMethod(defaultPaymentGateway ?? "cash");
                    setPayLater(false);
                    setDueDate("");
                    setOrderType("in_store");
                    setOrderNote("");
                    setIsSubmitting(false);
                    toast.success("Transaksi berhasil!");
                },
                onError: (errors) => {
                    setIsSubmitting(false);
                    toast.error(
                        Object.values(errors || {})[0] ||
                            "Gagal menyimpan transaksi"
                    );
                },
            }
        );
    }, [
        carts,
        payLater,
        selectedCustomer?.id,
        dueDate,
        isCashPayment,
        cash,
        payable,
        paymentMethod,
        splitMode,
        selectedBankAccount,
        activeSplitTenders,
        splitRemaining,
        orderType,
        orderNote,
        discount,
        redeemPointsInput,
        selectedVoucherId,
        fieldsPayload,
        setFieldInputs,
        shipping,
        offlineScopeKey,
        refreshPendingCount,
        defaultPaymentGateway,
        initialPricingPreview,
        resetSplitTenders,
        setActivePricingPreview,
        setDiscountInput,
        setRedeemPointsInput,
        setSelectedCustomer,
        setShippingInput,
        setSelectedVoucherId,
    ]);

    const handleSendToTable = () => {
        if (!selectedDineBillId) {
            toast.error("Pilih bill tujuan terlebih dahulu.");
            return;
        }
        if (!carts.length) {
            toast.error("Keranjang kosong.");
            return;
        }

        setIsSubmitting(true);

        router.post(
            route("dine-bills.submit-cart", selectedDineBillId),
            {},
            {
                onSuccess: () => {
                    setDiscountInput("");
                    setRedeemPointsInput("");
                    setCashInput("");
                    setShippingInput("");
                    setSelectedCustomer(null);
                    setSelectedBankAccount(null);
                    resetSplitTenders();
                    setSelectedVoucherId("");
                    setPaymentMethod(defaultPaymentGateway ?? "cash");
                    setPayLater(false);
                    setDueDate("");
                    setOrderType("in_store");
                    setOrderNote("");
                    setSelectedDineTable(null);
                    setSelectedDineBillId(null);
                    setIsSubmitting(false);
                    toast.success("Pesanan dikirim ke meja.");
                },
                onError: () => {
                    setIsSubmitting(false);
                    toast.error("Gagal mengirim ke meja.");
                },
            }
        );
    };

    return {
        cashInput,
        setCashInput,
        orderType,
        setOrderType,
        orderNote,
        setOrderNote,
        paymentMethod,
        setPaymentMethod,
        selectedDineTable,
        setSelectedDineTable,
        selectedDineBillId,
        setSelectedDineBillId,
        payLater,
        setPayLater,
        dueDate,
        setDueDate,
        isSubmitting,
        selectedBankAccount,
        setSelectedBankAccount,
        splitMode,
        setSplitMode,
        splitTenders,
        setSplitTenders,
        updateSplitTender,
        resetSplitTenders,
        toggleSplit,
        activeSplitTenders,
        splitRemaining,
        paymentOptions,
        isCashPayment,
        isDelivery,
        cash,
        quickCashNominals,
        handleOrderTypeChange,
        handleSubmitTransaction,
        handleSendToTable,
    };
}