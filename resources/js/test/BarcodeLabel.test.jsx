// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import BarcodeLabel from '../Components/Barcode/BarcodeLabel';

const product = {
    id: 1,
    title: 'Ayam Crispy Saus Mentai Spesial',
    barcode: '8991234567890',
    sell_price: 13000,
};

describe('BarcodeLabel: isi label muat di dalam kartu label', () => {
    it('ukuran 50x30: barcode lebih pendek, judul 1 baris, padding kecil', () => {
        const { container } = render(
            <BarcodeLabel product={product} size="50x30" showPrice />,
        );

        const label = container.querySelector('.barcode-label');
        expect(label).not.toBeNull();
        // Kartu 30mm = 113px: padding p-1 + judul 1 baris + svg 56px +
        // harga 11px = ~98px, muat. Sebelumnya svg 64px + judul 2 baris
        // + p-2 = ~131px sehingga isi meluber keluar kartu.
        expect(label.classList.contains('p-1')).toBe(true);
        const svg = container.querySelector('svg');
        expect(svg.getAttribute('height')).toBe('56px');
        expect(svg.querySelectorAll('rect').length).toBeGreaterThan(20);
        const title = screen.getByText(product.title);
        expect(title.className).toContain('line-clamp-1');
    });

    it('ukuran 70x50: tetap seperti semula', () => {
        const { container } = render(
            <BarcodeLabel product={product} size="70x50" showPrice />,
        );

        const label = container.querySelector('.barcode-label');
        expect(label.classList.contains('p-2')).toBe(true);
        const svg = container.querySelector('svg');
        expect(svg.getAttribute('height')).toBe('74px');
        const title = screen.getByText(product.title);
        expect(title.className).toContain('line-clamp-2');
    });
});
