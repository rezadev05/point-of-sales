// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import PrintToolbar from '../Components/Receipt/PrintToolbar';

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, href, ...props }) => <a href={href} {...props}>{children}</a>,
}));

globalThis.route = (name, params) => `/${name}/${JSON.stringify(params ?? '')}`;

const baseProps = {
    transaction: { invoice: 'TRX-1', access_token: 'token' },
    setPrintMode: vi.fn(),
    onBluetoothPrint: vi.fn(),
    bluetoothPrinting: false,
    showPaymentLink: false,
    showQris: false,
    canConfirmPayment: false,
    paymentMethodKey: 'cash',
    paymentStatusKey: 'paid',
    onOpenConfirm: vi.fn(),
};

describe('PrintToolbar', () => {
    it('mode thermal 58mm hanya menampilkan PDF dan Bluetooth 58mm', () => {
        render(<PrintToolbar {...baseProps} printMode="thermal58" />);

        expect(screen.queryByRole('button', { name: /Thermal/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /PDF Struk 58mm/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Bluetooth 58mm/ })).toBeInTheDocument();
    });

    it('mode invoice menampilkan PDF dan Bluetooth manual ukuran setting', () => {
        render(<PrintToolbar {...baseProps} printMode="invoice" bluetoothPaperSize="58mm" />);

        expect(screen.queryByRole('button', { name: /Thermal/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /PDF Invoice/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Bluetooth 58mm/ })).toBeInTheDocument();
    });

    it('tombol unduh QR hanya untuk QRIS Dinamis', () => {
        const { rerender } = render(
            <PrintToolbar {...baseProps} printMode="invoice" canDownloadQris />,
        );
        const download = screen.getByRole('link', { name: /Unduh QR QRIS/ });
        expect(download.getAttribute('href')).toContain('download=1');
        expect(download.getAttribute('download')).toBe('qris-TRX-1.svg');

        rerender(<PrintToolbar {...baseProps} printMode="invoice" canDownloadQris={false} />);
        expect(screen.queryByRole('link', { name: /Unduh QR QRIS/ })).not.toBeInTheDocument();
    });

    it('urutan tombol Bluetooth, PDF, Unduh QRIS, lalu Share', () => {
        render(
            <PrintToolbar
                {...baseProps}
                printMode="thermal58"
                canDownloadQris
            />,
        );

        const controls = [
            screen.getByRole('button', { name: /Bluetooth 58mm/ }),
            screen.getByRole('link', { name: /PDF Struk 58mm/ }),
            screen.getByRole('link', { name: /Unduh QR QRIS/ }),
            screen.getByRole('button', { name: /Share/ }),
        ];

        controls.slice(0, -1).forEach((control, index) => {
            expect(
                control.compareDocumentPosition(controls[index + 1]) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();
        });
    });

    it('teks Share memuat nama outlet, sosmed, dan link invoice', () => {
        const writeText = vi.fn();
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        });

        render(
            <PrintToolbar
                {...baseProps}
                printMode="invoice"
                storeName="Outlet Bogor Tengah"
                storeWebsite="@dcc.kth"
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: /Share/ }));

        expect(writeText).toHaveBeenCalledTimes(1);
        const text = writeText.mock.calls[0][0];
        expect(text).toContain('Outlet Bogor Tengah — Invoice TRX-1');
        expect(text).toContain('@dcc.kth');
        expect(text).toContain('/portal.transaction/');
    });
});
