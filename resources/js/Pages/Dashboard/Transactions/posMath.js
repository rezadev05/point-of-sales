export function summarizePricing(preview, fallbackSubtotal = 0) {
    const summary = preview?.summary ?? {};

    return {
        baseSubtotal: Number(summary.base_subtotal ?? fallbackSubtotal ?? 0),
        promoDiscount: Number(summary.promo_discount_total ?? 0),
        voucherDiscount: Number(summary.voucher_discount_total ?? 0),
        loyaltyDiscount: Number(summary.loyalty_discount_total ?? 0),
        taxTotal: Number(summary.tax_total ?? 0),
        // Exclusive ditambah ke total; inclusive hanya keterangan
        // (sudah termasuk harga produk). Preview lama tanpa rincian
        // diperlakukan exclusive seperti sebelumnya.
        taxExclusiveTotal: Number(
            summary.tax_exclusive_total ?? summary.tax_total ?? 0
        ),
        taxInclusiveTotal: Number(summary.tax_inclusive_total ?? 0),
        subtotal: Number(summary.subtotal_after_promo ?? 0),
        payable: Number(summary.grand_total ?? 0),
    };
}

/**
 * Nominal cepat hanya berasal dari pengaturan admin (SharedProps
 * `quickCashNominals`). Fungsi ini hanya menormalkan daftar tersebut:
 * tidak pernah menambahkan total tagihan atau nominal turunan total.
 * Uang pas hanya terisi lewat tombol "Uang Pas".
 */
export function normalizeQuickCashNominals(nominals) {
    if (!Array.isArray(nominals)) return [];

    return [
        ...new Set(
            nominals
                .map((amount) => Math.trunc(Number(amount)))
                .filter((amount) => Number.isFinite(amount) && amount > 0)
        ),
    ].sort((a, b) => a - b);
}

export function countCartItems(carts = []) {
    return carts.reduce((total, item) => total + Number(item.qty), 0);
}

export function pricingSignature(carts = []) {
    return carts.map((item) => `${item.id}:${item.qty}`).join('|');
}