// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import BarcodePrintModal from '../Components/Barcode/BarcodePrintModal';

describe('BarcodePrintModal: checkbox tampilkan harga/ongkir', () => {
    it('checkbox terpusat vertikal setinggi input Jumlah per Produk', () => {
        render(
            <BarcodePrintModal
                isOpen
                onClose={() => {}}
                products={[
                    { id: 1, title: 'Ayam Crispy', barcode: 'AYM001', sell_price: 13000 },
                ]}
            />,
        );

        for (const label of ['Tampilkan Harga', 'Tampilkan Ongkir']) {
            const checkbox = screen.getByLabelText(label);
            // Pembungkus checkbox: setinggi input (h-9) di ujung bawah grid
            // (self-end, sejajar input) dengan items-center.
            const wrapper = checkbox.closest('div');
            expect(wrapper.className).toContain('h-9');
            expect(wrapper.className).toContain('self-end');
            expect(wrapper.className).toContain('items-center');
            expect(checkbox).toBeInTheDocument();
        }
    });
});

describe('BarcodePrintModal: preview tanpa card', () => {
    it('preview tidak lagi dibungkus card, ukuran asli, dan bisa di-scroll kiri-kanan', () => {
        render(
            <BarcodePrintModal
                isOpen
                onClose={() => {}}
                products={[
                    { id: 1, title: 'Ayam Crispy', barcode: '8991234567890', sell_price: 13000 },
                ]}
            />,
        );

        // Card preview lama (kotak border garis putus-putus) sudah tidak ada:
        // grid label 764-809px lebih lebar dari isi modal, jadi card itu
        // tidak bisa meng-cover barcode. (Modal dirender via portal
        // Headless UI, jadi dicari di document, bukan container.)
        expect(document.querySelector('.border-dashed')).toBeNull();

        const grid = document.querySelector('.barcode-grid');
        expect(grid).not.toBeNull();
        // Tidak ada lagi pembungkus skala transform: grid tampil ukuran
        // aslinya, bukan diperkecil supaya muat.
        expect(grid.closest('[style*="scale("]')).toBeNull();
        // Area preview bisa di-scroll kiri-kanan bila grid lebih lebar
        // dari modal (dan tetap bisa di-scroll ke bawah).
        const previewBox = grid.closest('.overflow-x-auto');
        expect(previewBox).not.toBeNull();
        expect(previewBox.className).toContain('overflow-y-auto');
    });
});
