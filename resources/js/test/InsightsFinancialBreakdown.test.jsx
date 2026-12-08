// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import InsightsFinancialBreakdown from '../Components/Reports/InsightsFinancialBreakdown';

describe('InsightsFinancialBreakdown', () => {
    it('menampilkan seluruh komponen keuangan termasuk kolom kustom per nama dan PPN inclusive sebagai keterangan', () => {
        render(
            <InsightsFinancialBreakdown
                data={{
                    product_subtotal: 20000,
                    promo_discount_total: 2000,
                    subtotal_after_promo: 18000,
                    manual_discount_total: 1000,
                    voucher_discount_total: 500,
                    loyalty_discount_total: 500,
                    custom_reducing: [{ name: 'Diskon Tambahan', amount: 1000 }],
                    custom_reducing_total: 1000,
                    shipping_cost: 5000,
                    tax_exclusive_total: 1650,
                    tax_inclusive_total: 1100,
                    custom_additive: [{ name: 'Biaya Layanan', amount: 1000 }],
                    custom_additive_total: 1000,
                    grand_total: 22650,
                    completed_returns_total: 9000,
                    net_revenue_total: 13650,
                    profit_total: 4000,
                }}
            />,
        );

        expect(screen.getByText('Rincian Keuangan')).toBeTruthy();
        expect(screen.getByText('Ongkir')).toBeTruthy();
        expect(screen.getByText('Diskon Tambahan')).toBeTruthy();
        expect(screen.getByText('Biaya Layanan')).toBeTruthy();
        expect(screen.getByText('PPN (ditambah ke total)')).toBeTruthy();
        expect(
            screen.getByText('Termasuk PPN (sudah di harga produk)'),
        ).toBeTruthy();
        expect(screen.getByText('Grand Total')).toBeTruthy();
        expect(screen.getByText('Pendapatan Bersih')).toBeTruthy();
        expect(screen.getByText('Profit')).toBeTruthy();
    });

    it('tidak render tanpa data (tanpa permission)', () => {
        const { container } = render(
            <InsightsFinancialBreakdown data={null} />,
        );
        expect(container.textContent).toBe('');
    });
});
