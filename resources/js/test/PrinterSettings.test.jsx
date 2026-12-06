// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Printer from '../Pages/Dashboard/Settings/Printer';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        Head: () => null,
        usePage: () => ({ props: { receiptSettings: { store: { name: 'Dcelup Pamarican', phone: '081234567890', website: '@dcc.kth' }, timezone: 'Asia/Jakarta' } } }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            return {
                data,
                setData: (key, value) => setDataState((prev) => ({ ...prev, [key]: value })),
                post: () => {},
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Components/Receipt/ThermalReceipt', () => ({
    default: ({ storeWebsite }) => <div>Struk 80 {storeWebsite}</div>,
    ThermalReceipt58mm: ({ storeWebsite }) => <div>Struk 58 {storeWebsite}</div>,
}));

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

const mocks = vi.hoisted(() => ({
    buildReceiptBytes: vi.fn(() => new Uint8Array([1, 2, 3])),
    printViaBluetooth: vi.fn(async () => ({ transport: 'serial' })),
}));

vi.mock('@/Utils/escpos', () => ({
    buildReceiptBytes: mocks.buildReceiptBytes,
    drawerKickBytes: vi.fn(() => new Uint8Array([4])),
}));

vi.mock('@/Utils/bluetoothPrinter', () => ({
    connectBluetoothPrinter: vi.fn(async () => ({ transport: 'serial' })),
    disconnectBluetoothPrinter: vi.fn(async () => {}),
    printViaBluetooth: mocks.printViaBluetooth,
}));

globalThis.route = (name) => `/${name}`;

describe('Pengaturan Printer', () => {
    it('card full width, toggle grid, tombol Bluetooth sejajar, preview di bawah', async () => {
        const { container } = render(
            <Printer
                settings={{
                    printer_auto_print: false,
                    printer_paper_size: '58mm',
                    receipt_footer_text: '',
                }}
            />,
        );

        const form = container.querySelector('form');
        expect(form.className).toContain('w-full');
        expect(form.className).not.toContain('max-w-lg');

        const toggle = screen.getByRole("switch", {
            name: "Tampilkan logo toko",
        });
        expect(toggle.parentElement.className).toContain("sm:grid-cols-2");

        const connect = screen.getByRole('button', { name: 'Hubungkan Printer Bluetooth' });
        const testPrint = screen.getByRole('button', { name: 'Test Print Bluetooth' });
        const save = screen.getByRole('button', { name: 'Simpan Pengaturan' });
        expect(connect.parentElement).toBe(save.parentElement);
        expect(testPrint.parentElement).toBe(save.parentElement);

        fireEvent.click(testPrint);
        await waitFor(() => expect(mocks.printViaBluetooth).toHaveBeenCalled());
        expect(mocks.buildReceiptBytes).toHaveBeenCalledWith(
            expect.objectContaining({
                store_name: 'Dcelup Pamarican',
                store_phone: '081234567890',
                store_website: '@dcc.kth',
                invoice: 'TRX-CONTOH',
                payment_method_label: 'TUNAI',
            }),
            '58mm',
        );
        expect(testPrint.parentElement.className).toContain('flex-wrap');
        expect(connect.className).toContain('h-10');
        expect(save.className).toContain('h-10');

        const preview = screen.getByText('Preview 80mm');
        expect(
            form.compareDocumentPosition(preview) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(screen.getByText('Preview 58mm')).toBeInTheDocument();
        // Preview struk menampilkan sosmed Profil Toko.
        expect(screen.getByText('Struk 80 @dcc.kth')).toBeInTheDocument();
        expect(screen.getByText('Struk 58 @dcc.kth')).toBeInTheDocument();
    });

    it('toggle cetak otomatis berdampingan dropdown kertas, footer textarea multiline', () => {
        render(
            <Printer
                settings={{
                    printer_auto_print: true,
                    printer_paper_size: '58mm',
                    receipt_footer_text: 'Baris satu\nBaris dua',
                }}
            />,
        );

        const paper = screen.getByLabelText('Ukuran Kertas');
        const autoPrint = screen.getByRole("switch", {
            name: "Cetak otomatis via Bluetooth setelah transaksi",
        });
        // Satu baris grid dua kolom yang sama.
        const row = paper.closest('div').parentElement;
        expect(row.className).toContain('sm:grid-cols-2');
        expect(row.contains(autoPrint)).toBe(true);

        const footer = screen.getByLabelText('Teks Footer Struk');
        expect(footer.tagName).toBe('TEXTAREA');
        expect(footer.value).toBe('Baris satu\nBaris dua');
        fireEvent.change(footer, { target: { value: 'Satu\nDua\nTiga' } });
        expect(footer.value).toBe('Satu\nDua\nTiga');
    });
});
