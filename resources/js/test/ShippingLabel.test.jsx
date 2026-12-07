// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ShippingLabel from '../Components/Receipt/ShippingLabel';

const transaction = {
    invoice: 'TRX-URJZHN1ZCM',
    created_at: '2026-12-07T10:00:00',
    grand_total: 50000,
    customer: {
        name: 'Budi',
        phone: '081234567890',
        address: 'Jl. Raya No. 1',
        village_name: 'Pamarican',
    },
    details: [
        { product: { title: 'Ayam Crispy' }, qty: 2 },
    ],
};

describe('ShippingLabel: barcode resi asli', () => {
    it('merender CODE128 asli dari nomor invoice, hitam di atas putih', () => {
        const { container } = render(
            <div className="dark bg-slate-900">
                <ShippingLabel
                    transaction={transaction}
                    store={{ name: "D'Celup" }}
                />
            </div>,
        );

        // Ikon-ikon tabler juga merender <svg>; cari svg barcode-nya.
        const svg = [...container.querySelectorAll('svg')].find(
            (candidate) => candidate.querySelectorAll('rect').length > 0,
        );
        expect(svg).not.toBeUndefined();
        // CODE128 untuk 14 karakter: ratusan modul -> puluhan rect bar.
        expect(svg.querySelectorAll('rect').length).toBeGreaterThan(20);
        expect(svg.querySelector('g')?.getAttribute('fill')).toBe('#000000');
        // Pembungkus selalu putih walau di dalam dark mode.
        expect(svg.parentElement.style.backgroundColor).toBe(
            'rgb(255, 255, 255)',
        );
        // Nomor invoice tidak dicetak di dalam svg (sudah ada teksnya
        // di bawah barcode, seperti sebelumnya).
        expect(svg.querySelector('text')).toBeNull();
        // Garis palsu SimpleBarcode (span h-8 bg-black) sudah tidak ada.
        expect(container.querySelector('.bg-black')).toBeNull();
        // Nomor invoice tetap tampil sebagai teks di header dan footer.
        expect(screen.getAllByText('TRX-URJZHN1ZCM').length).toBe(2);
    });
});
