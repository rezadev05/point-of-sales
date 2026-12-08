import { useEffect, useMemo, useState } from "react";
import toast from "react-hot-toast";
import { pricingPreview } from "@/Services/transactions";
import {
    summarizePricing,
    pricingSignature,
} from "../posMath";

export default function usePosPricing({
    carts,
    cartsTotal,
    selectedCustomer,
    initialPricingPreview,
    transactionFields = [],
}) {
    const [activePricingPreview, setActivePricingPreview] = useState(initialPricingPreview);
    const [isLoadingPricing, setIsLoadingPricing] = useState(false);
    const [discountInput, setDiscountInput] = useState("");
    const [redeemPointsInput, setRedeemPointsInput] = useState("");
    const [shippingInput, setShippingInput] = useState("");
    const [selectedVoucherId, setSelectedVoucherId] = useState("");
    const [fieldInputs, setFieldInputs] = useState({});

    const setFieldInput = (fieldId, patch) =>
        setFieldInputs((prev) => ({
            ...prev,
            [fieldId]: { mode: "nominal", value: "", ...(prev[fieldId] ?? {}), ...patch },
        }));

    // Input kasir untuk kolom transaksi custom; server memvalidasi dan
    // menghitung nominalnya (tersembunyi/tidak dikenal/mode terlarang ditolak).
    const fieldsPayload = useMemo(
        () =>
            transactionFields
                .map((field) => {
                    const input = fieldInputs[field.id] ?? {};
                    return {
                        id: field.id,
                        mode: input.mode ?? field.default_mode ?? "nominal",
                        value: Number(input.value) || 0,
                    };
                })
                .filter((field) => field.value > 0),
        [transactionFields, fieldInputs]
    );

    const pricingItemsByCartId = useMemo(() => {
        const items = activePricingPreview?.items || [];

        return items.reduce((accumulator, item) => {
            accumulator[item.cart_id] = item;

            return accumulator;
        }, {});
    }, [activePricingPreview]);

    useEffect(() => {
        setActivePricingPreview(initialPricingPreview);
    }, [initialPricingPreview]);

    const discount = useMemo(
        () => Math.max(0, Number(discountInput) || 0),
        [discountInput]
    );
    const shipping = useMemo(
        () => Math.max(0, Number(shippingInput) || 0),
        [shippingInput]
    );
    const {
        baseSubtotal,
        promoDiscount,
        voucherDiscount,
        loyaltyDiscount,
        taxTotal,
        taxExclusiveTotal,
        taxInclusiveTotal,
        payable,
    } = useMemo(
        () => summarizePricing(activePricingPreview, cartsTotal),
        [activePricingPreview, cartsTotal]
    );
    const pricingDependency = useMemo(
        () => pricingSignature(carts),
        [carts]
    );

    useEffect(() => {
        if (carts.length === 0) {
            setActivePricingPreview({
                items: [],
                summary: {
                    base_subtotal: 0,
                    promo_discount_total: 0,
                    subtotal_after_promo: 0,
                    voucher_discount_total: 0,
                    loyalty_discount_total: 0,
                    manual_discount_total: 0,
                    custom_reducing_total: 0,
                    custom_additive_total: 0,
                    shipping_cost: 0,
                    tax_total: 0,
                    tax_exclusive_total: 0,
                    tax_inclusive_total: 0,
                    grand_total: 0,
                },
            });

            return;
        }

        let cancelled = false;
        setIsLoadingPricing(true);

        pricingPreview({
            customer_id: selectedCustomer?.id ?? null,
            discount,
            shipping_cost: shipping,
            redeem_points: Number(redeemPointsInput || 0),
            customer_voucher_id: selectedVoucherId || null,
            fields: fieldsPayload,
        })
            .then((response) => {
                if (!cancelled) {
                    setActivePricingPreview(response.data?.data ?? initialPricingPreview);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    toast.error("Gagal memuat promo aktif");
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setIsLoadingPricing(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [
        selectedCustomer?.id,
        pricingDependency,
        carts.length,
        initialPricingPreview,
        discount,
        shipping,
        redeemPointsInput,
        selectedVoucherId,
        fieldsPayload,
    ]);

    useEffect(() => {
        if (!selectedCustomer?.is_loyalty_member) {
            setRedeemPointsInput("");
            setSelectedVoucherId("");
        }
    }, [selectedCustomer?.id, selectedCustomer?.is_loyalty_member]);

    useEffect(() => {
        const eligibleVoucherIds = new Set(
            (activePricingPreview?.eligible_vouchers || []).map((voucher) =>
                String(voucher.id)
            )
        );

        if (selectedVoucherId && !eligibleVoucherIds.has(selectedVoucherId)) {
            setSelectedVoucherId("");
        }
    }, [activePricingPreview?.eligible_vouchers, selectedVoucherId]);

    return {
        activePricingPreview,
        setActivePricingPreview,
        isLoadingPricing,
        discountInput,
        setDiscountInput,
        redeemPointsInput,
        setRedeemPointsInput,
        shippingInput,
        setShippingInput,
        selectedVoucherId,
        setSelectedVoucherId,
        discount,
        shipping,
        pricingItemsByCartId,
        baseSubtotal,
        promoDiscount,
        voucherDiscount,
        loyaltyDiscount,
        taxTotal,
        taxExclusiveTotal,
        taxInclusiveTotal,
        payable,
        transactionFields,
        fieldInputs,
        setFieldInput,
        setFieldInputs,
        fieldsPayload,
    };
}