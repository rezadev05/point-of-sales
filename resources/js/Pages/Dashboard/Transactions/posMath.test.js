import { describe, expect, it } from 'vitest';
import {
    countCartItems,
    normalizeQuickCashNominals,
    pricingSignature,
    summarizePricing,
} from './posMath';

describe('posMath', () => {
    it('summarizes a pricing preview', () => {
        const totals = summarizePricing({
            summary: {
                base_subtotal: 100000,
                promo_discount_total: 5000,
                subtotal_after_promo: 95000,
                voucher_discount_total: 0,
                loyalty_discount_total: 0,
                tax_total: 10450,
                grand_total: 105450,
            },
        });

        expect(totals.baseSubtotal).toBe(100000);
        expect(totals.payable).toBe(105450);
        // Preview lama tanpa rincian: pajak diperlakukan exclusive.
        expect(totals.taxExclusiveTotal).toBe(10450);
        expect(totals.taxInclusiveTotal).toBe(0);
    });

    it('memisahkan PPN exclusive dan inclusive', () => {
        const totals = summarizePricing({
            summary: {
                tax_total: 2750,
                tax_exclusive_total: 1650,
                tax_inclusive_total: 1100,
                grand_total: 27750,
            },
        });

        expect(totals.taxExclusiveTotal).toBe(1650);
        expect(totals.taxInclusiveTotal).toBe(1100);
        expect(totals.payable).toBe(27750);
    });

    it('falls back to the cart total when the preview is empty', () => {
        expect(summarizePricing({}, 75000).baseSubtotal).toBe(75000);
        expect(summarizePricing(null, 75000).payable).toBe(0);
    });

    it('keeps quick cash nominals only from the admin list, sorted', () => {
        // Total tagihan (mis. 55000) tidak pernah ditambahkan otomatis;
        // yang tampil persis nominal aktif dari admin.
        expect(normalizeQuickCashNominals([100000, 20000, 50000])).toEqual([
            20000, 50000, 100000,
        ]);
        expect(normalizeQuickCashNominals([55000])).toEqual([55000]);
    });

    it('normalizes admin nominals and drops invalid values', () => {
        expect(normalizeQuickCashNominals([])).toEqual([]);
        expect(normalizeQuickCashNominals(undefined)).toEqual([]);
        expect(normalizeQuickCashNominals(null)).toEqual([]);
        expect(normalizeQuickCashNominals('50000')).toEqual([]);
        expect(
            normalizeQuickCashNominals([50000, 50000, 0, -10000, 'abc', null, 20000.9])
        ).toEqual([20000, 50000]);
    });

    it('counts cart quantities and builds a pricing signature', () => {
        const carts = [
            { id: 3, qty: 2 },
            { id: 7, qty: 1 },
        ];

        expect(countCartItems(carts)).toBe(3);
        expect(pricingSignature(carts)).toBe('3:2|7:1');
    });
});