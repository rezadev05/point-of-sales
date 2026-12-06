// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ThermalReceipt, {
    ThermalReceipt58mm,
} from '../Components/Receipt/ThermalReceipt';

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

const transaction = {
    invoice: 'TRX-1',
    created_at: '2026-12-06T12:00:00+07:00',
    cashier: { name: 'Kasir' },
    customer: { name: 'Umum' },
    grand_total: 13000,
    cash: 13000,
    change: 0,
    payment_method: 'qris',
    qr_string: 'qris-dinamis',
    details: [
        {
            id: 1,
            qty: 1,
            price: 13000,
            unit_price: 13000,
            base_unit_price: 15000,
            discount_total: 2000,
            pricing_rule_name: 'Promo contoh',
            product: { title: 'Ayam Crispy Original' },
        },
    ],
};

describe('ThermalReceipt dark mode', () => {
    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])('preview %s selalu kertas putih dengan teks hitam', (paperSize, Receipt) => {
        const { container } = render(
            <div className="dark bg-slate-950 text-white">
                <Receipt
                    transaction={transaction}
                    storeName="D'Celup Chicken Crispy"
                    storeWebsite="@dcc.kth"
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />
            </div>,
        );

        const receipt = container.querySelector('.thermal-receipt');
        expect(receipt).toHaveClass('bg-white');
        expect(receipt).toHaveClass('text-black');
        expect(receipt.className).toContain('[&_*]:text-black');
        expect(receipt.style.width).toBe(paperSize);
        expect(receipt.style.colorScheme).toBe('light');
        expect(screen.getByText("D'Celup Chicken Crispy")).toBeInTheDocument();
        expect(screen.getByText('@dcc.kth')).toBeInTheDocument();
        expect(screen.getByText(/Promo:/).closest('div')).toHaveClass('text-black');
        expect(screen.getByText('Scan QRIS !')).toBeInTheDocument();
        expect(screen.getByAltText('QRIS')).toHaveClass('bg-white');
        expect(receipt.querySelectorAll('.bg-black').length).toBeGreaterThan(0);
        const separators = receipt.querySelectorAll('.receipt-separator');
        expect(separators).toHaveLength(5);
        separators.forEach((separator) => {
            expect(separator).toHaveClass('text-center');
            expect(separator).toHaveClass('whitespace-nowrap');
            expect(separator).toHaveClass('overflow-hidden');
            expect(separator.style.fontSize).toBe('3.75mm');
            expect(separator.textContent).toMatch(
                paperSize === '58mm' ? /^-{24}$/ : /^[=-]{32}$/,
            );
        });
    });
});
