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
        // Kartu 30mm = 113px: padding p-1 + judul 1 baris + svg 66px +
        // harga 11px = ~107px, muat. Sebelumnya svg 64px + judul 2 baris
        // + p-2 = ~131px sehingga isi meluber keluar kartu.
        expect(label.classList.contains('p-1')).toBe(true);
        const svg = container.querySelector('svg');
        // Tinggi svg = bar 32 + teks 12 + textMargin 2 + margin 10 + 10.
        expect(svg.getAttribute('height')).toBe('66px');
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
        // Tinggi svg = bar 50 + teks 12 + textMargin 2 + margin 10 + 10.
        expect(svg.getAttribute('height')).toBe('84px');
        const title = screen.getByText(product.title);
        expect(title.className).toContain('line-clamp-2');
    });
});

describe('BarcodeLabel: barcode muat di lebar label dengan quiet zone', () => {
    // Lebar konten label di jendela cetak (padding 2mm tiap sisi):
    // 50x30 -> 46mm (~174px), 70x50 -> 66mm (~249px), 100x50 -> 96mm (~363px).
    const contentWidths = { '50x30': 174, '70x50': 249, '100x50': 363 };

    it.each(Object.entries(contentWidths))(
        'ukuran %s: SVG tidak lebih lebar dari isi label (kode 12 karakter)',
        (size, maxWidth) => {
            const { container } = render(
                <BarcodeLabel
                    product={{ ...product, barcode: 'AYMCRSLDHTNS' }}
                    size={size}
                    showPrice
                />,
            );

            const svg = container.querySelector('svg');
            expect(parseFloat(svg.getAttribute('width'))).toBeLessThanOrEqual(maxWidth);
            // SVG tidak dijepit: tanpa max-w-full dan flex-shrink 0.
            expect(svg.classList.contains('max-w-full')).toBe(false);
            expect(svg.style.flexShrink).toBe('0');
            // Quiet zone: JsBarcode menaruh margin sebagai translasi grup
            // (translate(10, 10)), jadi bar pertama mulai 10px dari tepi
            // kiri SVG dan bar terakhir berakhir 10px sebelum tepi kanan.
            const group = svg.querySelector('g');
            expect(group).not.toBeNull();
            expect(group.getAttribute('transform')).toBe('translate(10, 10)');
            const bars = [...svg.querySelectorAll('g rect')];
            expect(bars.length).toBeGreaterThan(0);
            const lastRight = Math.max(
                ...bars.map((rect) => parseFloat(rect.getAttribute('x')) + parseFloat(rect.getAttribute('width'))),
            );
            const svgWidth = parseFloat(svg.getAttribute('width'));
            expect(lastRight + 10).toBeLessThanOrEqual(svgWidth - 10);
        },
    );

    it('kode asli Reza 11 karakter di 70x50 tidak lagi melebar sampai tepi sel', () => {
        const { container } = render(
            <BarcodeLabel
                product={{ ...product, barcode: 'AYMCRSBQSNS' }}
                size="70x50"
                showPrice
            />,
        );

        const svg = container.querySelector('svg');
        // Sebelum perbaikan: 156 modul x 2 = 312px + margin, lebih lebar
        // dari isi label ~249px sehingga dijepit sampai ke tepi sel dan
        // tidak bisa discan (screenshot print dialog Reza).
        expect(parseFloat(svg.getAttribute('width'))).toBeLessThanOrEqual(249);
    });
});
