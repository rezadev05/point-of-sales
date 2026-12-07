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
