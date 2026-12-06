// @vitest-environment jsdom
import { render, waitFor } from '@testing-library/react';
import { beforeEach } from 'vitest';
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
            printerSettings: { autoPrint: true, paperSize: '58mm' },
            receiptSettings: { outlet: { name: 'Outlet' }, footerText: 'Terima kasih', timezone: 'Asia/Jakarta' },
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
    const transaction = (overrides = {}) => ({
        id: 1,
        invoice: 'TRX-1',
        created_at: new Date().toISOString(),
        payment_status: 'paid',
        payment_method: 'qris',
        grand_total: 15000,
        details: [{ id: 1, qty: 1, price: 15000, product: { title: 'Ayam' } }],
        ...overrides,
    });

    beforeEach(() => {
        window.sessionStorage.clear();
        mocks.printViaBluetooth.mockClear();
        mocks.buildReceiptBytes.mockClear();
    });

    it('transaksi baru mencetak otomatis via Bluetooth ukuran setting 58mm', async () => {
        render(<Print transaction={transaction()} />);

        await waitFor(() => expect(mocks.printViaBluetooth).toHaveBeenCalledTimes(1));
        expect(mocks.buildReceiptBytes).toHaveBeenCalledWith(
            expect.objectContaining({ invoice: 'TRX-1' }),
            '58mm',
        );
    });

    it('membuka kembali invoice transaksi lama tidak mencari Bluetooth', async () => {
        render(
            <Print
                transaction={transaction({
                    id: 2,
                    invoice: 'TRX-LAMA',
                    created_at: '2026-12-01T10:00:00.000Z',
                })}
            />,
        );

        await new Promise((resolve) => setTimeout(resolve, 50));
        expect(mocks.printViaBluetooth).not.toHaveBeenCalled();
    });

    it('flag sekali pakai: reload/remount transaksi sama tidak mencetak lagi', async () => {
        const first = render(<Print transaction={transaction()} />);
        await waitFor(() => expect(mocks.printViaBluetooth).toHaveBeenCalledTimes(1));
        first.unmount();

        render(<Print transaction={transaction()} />);
        await new Promise((resolve) => setTimeout(resolve, 50));
        expect(mocks.printViaBluetooth).toHaveBeenCalledTimes(1);
    });
});
