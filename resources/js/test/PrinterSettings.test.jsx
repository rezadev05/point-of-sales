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
    connectBluetoothPrinter: vi.fn(async () => ({ transport: 'serial' })),
    disconnectBluetoothPrinter: vi.fn(async () => {}),
    detectBluetoothPrinterConnection: vi.fn(async () => false),
    isBluetoothPrinterConnected: vi.fn(() => false),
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
    connectBluetoothPrinter: mocks.connectBluetoothPrinter,
    disconnectBluetoothPrinter: mocks.disconnectBluetoothPrinter,
    detectBluetoothPrinterConnection: mocks.detectBluetoothPrinterConnection,
    isBluetoothPrinterConnected: mocks.isBluetoothPrinterConnected,
    onBluetoothPrinterDisconnect: mocks.onBluetoothPrinterDisconnect,
    printViaBluetooth: mocks.printViaBluetooth,
}));

globalThis.route = (name) => `/${name}`;

function renderPrinter(settings = {}) {
    return render(
        <Printer
            settings={{
                printer_auto_print: false,
                printer_paper_size: '58mm',
                receipt_footer_text: '',
                ...settings,
            }}
        />,
    );
}

function statusBadge() {
    return screen.getByRole('status');
}

function statusDotClass() {
    return statusBadge().querySelector('span').className;
}

describe('Pengaturan Printer', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.disconnectCallback = null;
        mocks.detectBluetoothPrinterConnection.mockResolvedValue(false);
        mocks.isBluetoothPrinterConnected.mockReturnValue(false);
    });

    it('card full width, toggle grid, preview di bawah', async () => {
        const { container } = renderPrinter();

        const form = container.querySelector('form');
        expect(form.className).toContain('w-full');
        expect(form.className).not.toContain('max-w-lg');

        const toggle = screen.getByRole("switch", {
            name: "Tampilkan logo toko",
        });
        expect(toggle.parentElement.className).toContain("sm:grid-cols-2");

        // Status awal Disconnect: badge merah, tombol Connect, dan
        // tombol ikon aksi tampil tapi nonaktif (bukan disembunyikan).
        // Probe otomatis saat halaman dimuat sudah jalan (perangkat
        // yang diizinkan tidak ada, jadi tetap Disconnect).
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(1);
        expect(statusBadge()).toHaveTextContent('Disconnect');
        expect(statusDotClass()).toContain('bg-rose-500');
        const connect = screen.getByRole('button', { name: 'Connect' });
        expect(screen.queryByRole('button', { name: 'Disconnect' })).not.toBeInTheDocument();
        const testPrint = screen.getByRole('button', { name: 'Test Print' });
        const kick = screen.getByRole('button', { name: 'Buka Laci' });
        expect(testPrint).toBeDisabled();
        expect(kick).toBeDisabled();
        // Tombol aksi hanya ikon, tanpa teks label.
        expect(testPrint).toHaveTextContent('');
        expect(kick).toHaveTextContent('');
        expect(testPrint).toHaveAttribute('title', 'Test Print');
        expect(kick).toHaveAttribute('title', 'Buka Laci');

        const save = screen.getByRole('button', { name: 'Simpan Pengaturan' });
        expect(connect.parentElement).toBe(save.parentElement);
        expect(testPrint.parentElement).toBe(save.parentElement);
        expect(kick.parentElement).toBe(save.parentElement);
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

    it('status awal Disconnect bila tidak ada perangkat yang diizinkan: probe otomatis jalan, Connect manual tetap berfungsi', async () => {
        renderPrinter();

        // Probe otomatis saat halaman dimuat, tapi tidak ada perangkat
        // yang diizinkan sehingga status tetap Disconnect.
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(1);
        expect(statusBadge()).toHaveTextContent('Disconnect');
        expect(screen.getByRole('button', { name: 'Connect' })).toBeInTheDocument();
        expect(mocks.connectBluetoothPrinter).not.toHaveBeenCalled();
        expect(mocks.isBluetoothPrinterConnected).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));
    });

    it('mount dengan perangkat yang sudah diizinkan: connect otomatis tanpa klik', async () => {
        mocks.detectBluetoothPrinterConnection.mockResolvedValue(true);
        renderPrinter();

        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));
        expect(statusDotClass()).toContain('bg-emerald-500');
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(1);
        // Sambung otomatis, bukan lewat tombol Connect.
        expect(mocks.connectBluetoothPrinter).not.toHaveBeenCalled();
        expect(screen.getByRole('button', { name: 'Disconnect' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Test Print' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Buka Laci' })).toBeEnabled();
    });

    it('klik Connect: badge hijau, tombol Disconnect, ikon aksi aktif dan berfungsi', async () => {
        renderPrinter();

        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));
        expect(statusDotClass()).toContain('bg-emerald-500');
        expect(mocks.connectBluetoothPrinter).toHaveBeenCalledTimes(1);

        expect(screen.queryByRole('button', { name: 'Connect' })).not.toBeInTheDocument();
        const disconnect = screen.getByRole('button', { name: 'Disconnect' });
        const testPrint = screen.getByRole('button', { name: 'Test Print' });
        const kick = screen.getByRole('button', { name: 'Buka Laci' });
        expect(testPrint).toBeEnabled();
        expect(kick).toBeEnabled();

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
        expect(disconnect).toBeInTheDocument();
    });

    it('klik Disconnect: kembali ke Disconnect dan TIDAK ada percobaan sambung otomatis lagi, lalu Connect tersambung lagi', async () => {
        renderPrinter();

        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));

        fireEvent.click(screen.getByRole('button', { name: 'Disconnect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Disconnect'));
        expect(statusDotClass()).toContain('bg-rose-500');
        expect(mocks.disconnectBluetoothPrinter).toHaveBeenCalledTimes(1);

        const testPrint = screen.getByRole('button', { name: 'Test Print' });
        const kick = screen.getByRole('button', { name: 'Buka Laci' });
        expect(testPrint).toBeDisabled();
        expect(kick).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Connect' })).toBeInTheDocument();

        // Tanpa klik Connect lagi, tidak ada upaya sambung ulang —
        // penanda "diputuskan pengguna" menghalangi probe, bahkan
        // setelah jeda percobaan ulang berlalu.
        await new Promise((resolve) => setTimeout(resolve, 1700));
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(1);
        expect(mocks.connectBluetoothPrinter).toHaveBeenCalledTimes(1);
        expect(statusBadge()).toHaveTextContent('Disconnect');

        // Setelah pengguna menekan Connect lagi, tersambung seperti biasa.
        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));
        expect(mocks.connectBluetoothPrinter).toHaveBeenCalledTimes(2);
    }, 10000);

    it('printer putus tak terduga: SATU percobaan sambung ulang, lalu tetap Disconnect bila gagal', async () => {
        renderPrinter();

        fireEvent.click(screen.getByRole('button', { name: 'Connect' }));
        await waitFor(() => expect(statusBadge()).toHaveTextContent('Connect'));
        expect(mocks.disconnectCallback).toBeTypeOf('function');
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(1);

        act(() => {
            mocks.disconnectCallback();
        });

        await waitFor(() =>
            expect(screen.getByRole('button', { name: 'Connect' })).toBeInTheDocument(),
        );
        expect(statusBadge()).toHaveTextContent('Disconnect');
        expect(statusDotClass()).toContain('bg-rose-500');
        expect(screen.getByRole('button', { name: 'Test Print' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Buka Laci' })).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Disconnect' })).not.toBeInTheDocument();
        // Putus bukan oleh pengguna: satu percobaan ulang dilakukan.
        await new Promise((resolve) => setTimeout(resolve, 1700));
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(2);
        // Dan hanya satu kali — tidak ada loop percobaan tanpa henti.
        await new Promise((resolve) => setTimeout(resolve, 1700));
        expect(mocks.detectBluetoothPrinterConnection).toHaveBeenCalledTimes(2);
        expect(statusBadge()).toHaveTextContent('Disconnect');
        expect(mocks.connectBluetoothPrinter).toHaveBeenCalledTimes(1);
    }, 10000);

    it('koneksi yang masih hidup di sesi ini: status awal langsung Connect tanpa klik dan tanpa probe', () => {
        mocks.isBluetoothPrinterConnected.mockReturnValue(true);
        renderPrinter();

        expect(statusBadge()).toHaveTextContent('Connect');
        expect(statusDotClass()).toContain('bg-emerald-500');
        expect(screen.getByRole('button', { name: 'Disconnect' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Test Print' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Buka Laci' })).toBeEnabled();
        expect(mocks.connectBluetoothPrinter).not.toHaveBeenCalled();
        expect(mocks.detectBluetoothPrinterConnection).not.toHaveBeenCalled();
    });

    it('toggle cetak otomatis berdampingan dropdown kertas, footer textarea multiline', async () => {
        renderPrinter({
            printer_auto_print: true,
            receipt_footer_text: 'Baris satu\nBaris dua',
        });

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

        // Status awal Disconnect: tombol Connect tampil.
        expect(screen.getByRole('button', { name: 'Connect' })).toBeInTheDocument();
    });
});
