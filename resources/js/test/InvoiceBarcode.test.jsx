// @vitest-environment jsdom
import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import InvoiceBarcode from '../Components/Receipt/InvoiceBarcode';

describe('InvoiceBarcode', () => {
    it('merender CODE128 asli: bar hitam di atas putih dengan nilai tercetak', () => {
        const { container } = render(
            <div className="dark bg-slate-900">
                <InvoiceBarcode value="TRX-URJZHN1ZCM" width={2} height={56} />
            </div>,
        );

        const svg = container.querySelector('svg');
        expect(svg).not.toBeNull();
        // CODE128 untuk 14 karakter: ratusan modul -> puluhan rect bar.
        expect(svg.querySelectorAll('rect').length).toBeGreaterThan(20);
        expect(svg.querySelector('text')?.textContent).toBe('TRX-URJZHN1ZCM');
        // Grup svg memakai fill hitam eksplisit (bukan currentColor/warna tema).
        expect(svg.querySelector('g')?.getAttribute('fill')).toBe('#000000');
        // Pembungkus selalu putih walau di dalam dark mode.
        expect(svg.parentElement.style.backgroundColor).toBe(
            'rgb(255, 255, 255)',
        );
        expect(svg.style.backgroundColor).toBe('rgb(255, 255, 255)');
    });

    it('tidak merender apa pun tanpa nilai', () => {
        const { container } = render(<InvoiceBarcode value="" />);
        expect(container.querySelector('svg')).toBeNull();
    });
});
