// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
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

    it('mode invoice hanya menampilkan PDF tanpa Thermal dan Bluetooth', () => {
        render(<PrintToolbar {...baseProps} printMode="invoice" />);

        expect(screen.queryByRole('button', { name: /Thermal/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /PDF Invoice/ })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Bluetooth/ })).not.toBeInTheDocument();
    });
});
