// @vitest-environment jsdom
import { render, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Print from '../Pages/Dashboard/Transactions/Print';

const mocks = vi.hoisted(() => ({
    buildReceiptBytes: vi.fn(() => new Uint8Array([1, 2, 3])),
    printViaBluetooth: vi.fn(async () => ({ transport: 'serial', deviceName: 'Printer' })),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { reload: vi.fn() },
    usePage: () => ({
        props: {
            storeProfile: { name: 'Toko' },
            printerSettings: { autoPrint: true, paperSize: '58mm' },
            receiptSettings: { store: { name: 'Toko' }, footerText: 'Terima kasih' },
        },
    }),
}));

vi.mock('@/Components/Receipt/ThermalReceipt', () => ({
    default: () => <div>Thermal 80</div>,
    ThermalReceipt58mm: () => <div>Thermal 58</div>,
}));
vi.mock('@/Components/Receipt/ShippingLabel', () => ({ default: () => <div>Resi</div> }));
vi.mock('@/Components/Receipt/PrintToolbar', () => ({ default: () => <div>Toolbar</div> }));
vi.mock('@/Components/Receipt/PrintInvoiceView', () => ({ default: () => <div>Invoice</div> }));
vi.mock('@/Components/Receipt/PrintPaymentModal', () => ({ default: () => null }));
vi.mock('@/Utils/authorization', () => ({ useAuthorization: () => ({ can: () => true }) }));
vi.mock('@/Hooks/usePasswordConfirm', () => ({
    usePasswordConfirm: () => ({
        confirmWithPassword: vi.fn(),
        passwordConfirmDialog: null,
    }),
}));
vi.mock('@/Utils/escpos', () => ({
    buildReceiptBytes: mocks.buildReceiptBytes,
    drawerKickBytes: vi.fn(() => new Uint8Array([4])),
}));
vi.mock('@/Utils/bluetoothPrinter', () => ({
    printViaBluetooth: mocks.printViaBluetooth,
}));
vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn(), loading: vi.fn() },
}));

globalThis.route = (name) => `/${name}`;

describe('auto print halaman print', () => {
    it('mencetak otomatis via Bluetooth ukuran setting 58mm', async () => {
        render(
            <Print
                transaction={{
                    id: 1,
                    invoice: 'TRX-1',
                    created_at: '2026-12-06T10:00:00',
                    payment_status: 'paid',
                    payment_method: 'qris',
                    grand_total: 15000,
                    details: [{ id: 1, qty: 1, price: 15000, product: { title: 'Ayam' } }],
                }}
            />,
        );

        await waitFor(() => expect(mocks.printViaBluetooth).toHaveBeenCalled());
        expect(mocks.buildReceiptBytes).toHaveBeenCalledWith(
            expect.objectContaining({ invoice: 'TRX-1' }),
            '58mm',
        );
    });
});
