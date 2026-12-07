// @vitest-environment jsdom
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
    detectBluetoothPrinterConnection: vi.fn(async () => false),
    disconnectCallback: null,
    onBluetoothPrinterDisconnect: vi.fn((cb) => {
        mocks.disconnectCallback = cb;
        return () => {};
    }),
}));

vi.mock('@/Utils/escpos', () => ({
    buildReceiptBytes: mocks.buildReceiptBytes,
    drawerKickBytes: vi.fn(() => new Uint8Array([4])),
}));

vi.mock('@/Utils/bluetoothPrinter', () => ({
    connectBluetoothPrinter: vi.fn(async () => ({ transport: 'serial' })),
    detectBluetoothPrinterConnection: mocks.detectBluetoothPrinterConnection,
    disconnectBluetoothPrinter: vi.fn(async () => {}),
    onBluetoothPrinterDisconnect: mocks.onBluetoothPrinterDisconnect,
    printViaBluetooth: mocks.printViaBluetooth,
}));

globalThis.route = (name) => `/${name}`;

describe('Pengaturan Printer', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.disconnectCallback = null;
        mocks.detectBluetoothPrinterConnection.mockResolvedValue(false);
    });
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

        // Saat mount status masih diperiksa, lalu jatuh ke belum terhubung:
        // hanya tombol Hubungkan yang tampil, bukan Test Print.
        expect(screen.getByRole('button', { name: 'Memeriksa printer…' })).toBeDisabled();
        const connect = await screen.findByRole('button', { name: 'Hubungkan Printer Bluetooth' });
        expect(screen.queryByRole('button', { name: 'Memeriksa printer…' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Test Print Bluetooth' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Buka Laci (Kick)' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Putuskan' })).not.toBeInTheDocument();

        const save = screen.getByRole('button', { name: 'Simpan Pengaturan' });
        expect(connect.parentElement).toBe(save.parentElement);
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

    it('saat probe menemukan printer terhubung: hanya Test Print, Buka Laci, Putuskan', async () => {
        mocks.detectBluetoothPrinterConnection.mockResolvedValue(true);
        render(
            <Printer
                settings={{
                    printer_auto_print: false,
                    printer_paper_size: '58mm',
                    receipt_footer_text: '',
                }}
            />,
        );

        const testPrint = await screen.findByRole('button', { name: 'Test Print Bluetooth' });
        expect(screen.queryByRole('button', { name: 'Hubungkan Printer Bluetooth' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Memeriksa printer…' })).not.toBeInTheDocument();
        const kick = screen.getByRole('button', { name: 'Buka Laci (Kick)' });
        const disconnect = screen.getByRole('button', { name: 'Putuskan' });
        const save = screen.getByRole('button', { name: 'Simpan Pengaturan' });
        expect(testPrint.parentElement).toBe(save.parentElement);
        expect(kick.parentElement).toBe(save.parentElement);
        expect(disconnect.parentElement).toBe(save.parentElement);
        expect(testPrint.parentElement.className).toContain('flex-wrap');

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

        fireEvent.click(kick);
        await waitFor(() => expect(mocks.printViaBluetooth).toHaveBeenCalledTimes(2));
    });

    it('saat probe belum selesai: hanya tombol Memeriksa printer yang tampil', () => {
        mocks.detectBluetoothPrinterConnection.mockImplementation(() => new Promise(() => {}));
        render(
            <Printer
                settings={{
                    printer_auto_print: false,
                    printer_paper_size: '58mm',
                    receipt_footer_text: '',
                }}
            />,
        );

        expect(screen.getByRole('button', { name: 'Memeriksa printer…' })).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Hubungkan Printer Bluetooth' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Test Print Bluetooth' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Buka Laci (Kick)' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Putuskan' })).not.toBeInTheDocument();
    });

    it('saat printer putus di tengah jalan: kembali ke tombol Hubungkan', async () => {
        mocks.detectBluetoothPrinterConnection.mockResolvedValue(true);
        render(
            <Printer
                settings={{
                    printer_auto_print: false,
                    printer_paper_size: '58mm',
                    receipt_footer_text: '',
                }}
            />,
        );

        await screen.findByRole('button', { name: 'Test Print Bluetooth' });
        expect(mocks.disconnectCallback).toBeTypeOf('function');

        act(() => {
            mocks.disconnectCallback();
        });

        await waitFor(() =>
            expect(screen.getByRole('button', { name: 'Hubungkan Printer Bluetooth' })).toBeInTheDocument(),
        );
        expect(screen.queryByRole('button', { name: 'Test Print Bluetooth' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Buka Laci (Kick)' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Putuskan' })).not.toBeInTheDocument();
    });

    it('toggle cetak otomatis berdampingan dropdown kertas, footer textarea multiline', async () => {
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

        // Probe koneksi selesai: tombol Hubungkan tampil (belum terhubung).
        await screen.findByRole('button', { name: 'Hubungkan Printer Bluetooth' });
    });
});
