// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Whatsapp from '../Pages/Dashboard/Settings/Whatsapp';

const mocks = vi.hoisted(() => ({
    formPost: vi.fn(),
    httpGet: vi.fn(),
    httpPost: vi.fn(),
    toastSuccess: vi.fn(),
    toastError: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, href, ...props }) => <a href={href} {...props}>{children}</a>,
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (key, value) =>
                setDataState((previous) => ({ ...previous, [key]: value }));

            return {
                data,
                setData,
                post: mocks.formPost,
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('@/Services/http', () => ({
    get: (...args) => mocks.httpGet(...args),
    post: (...args) => mocks.httpPost(...args),
}));

vi.mock('react-hot-toast', () => ({
    default: { success: mocks.toastSuccess, error: mocks.toastError },
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));
vi.mock('@/Components/UI/PageHeader', () => ({
    default: ({ title }) => <h1>{title}</h1>,
}));
vi.mock('@/Components/UI/Button', () => ({
    default: ({ children, onClick, disabled }) => (
        <button onClick={onClick} disabled={disabled}>{children}</button>
    ),
}));
vi.mock('@/Components/UI/Field', () => ({
    default: ({ label, hint, children }) => (
        <label>
            {label}
            {children}
            {hint && <span>{hint}</span>}
        </label>
    ),
}));
vi.mock('@/Components/UI/Input', () => ({
    default: (props) => <input {...props} />,
}));
vi.mock('@/Components/UI/Switch', () => ({
    default: ({ checked, onChange, label }) => (
        <label>
            <input type="checkbox" checked={checked} onChange={onChange} />
            {label}
        </label>
    ),
}));

globalThis.route = (name) => `/${name}`;

const settings = {
    wa_service_url: 'http://127.0.0.1:3001',
    wa_enabled: true,
    wa_auto_reminder: false,
    wa_auto_receipt: false,
};

describe('Pengaturan WhatsApp', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('hubungkan memakai request JSON dan menampilkan pesan gagal yang jelas', async () => {
        const message = 'Service WhatsApp tidak terjangkau di http://127.0.0.1:3001.';
        mocks.httpPost.mockResolvedValue({ data: { status: false, message } });

        render(<Whatsapp settings={settings} waStatus={{ connected: false, phone: null, qr: null, starting: false }} />);

        fireEvent.click(screen.getByText('Hubungkan WhatsApp'));

        await waitFor(() => expect(mocks.toastError).toHaveBeenCalledWith(message));
        expect(mocks.httpPost).toHaveBeenCalledWith('/settings.whatsapp.start');
        expect(mocks.formPost).not.toHaveBeenCalled();
        expect(screen.getByText(message)).toBeTruthy();
    });

    it('hubungkan sukses memulai polling status dan menampilkan QR', async () => {
        mocks.httpPost.mockResolvedValue({
            data: { status: true, message: 'Service WhatsApp memulai koneksi.' },
        });
        mocks.httpGet.mockResolvedValue({
            data: { connected: false, phone: null, qr: 'data:image/png;base64,qr', starting: true, error: null },
        });

        render(<Whatsapp settings={settings} waStatus={{ connected: false, phone: null, qr: null, starting: false }} />);

        fireEvent.click(screen.getByText('Hubungkan WhatsApp'));

        await waitFor(() => expect(screen.getByAltText('QR Code')).toBeTruthy());
        expect(mocks.httpGet).toHaveBeenCalledWith('/settings.whatsapp.status');
        expect(mocks.formPost).not.toHaveBeenCalled();
    });

    it('error status awal ditampilkan di kartu status', () => {
        const message = 'Token whatsapp-service tidak cocok.';
        render(
            <Whatsapp
                settings={settings}
                waStatus={{ connected: false, phone: null, qr: null, starting: false, error: message }}
            />,
        );

        expect(screen.getByText(message)).toBeTruthy();
        expect(screen.getByText('Terputus')).toBeTruthy();
    });

    it('alamat service yang belum disimpan tidak dipakai untuk menghubungkan', async () => {
        render(<Whatsapp settings={settings} waStatus={{ connected: false, phone: null, qr: null, starting: false }} />);

        fireEvent.change(screen.getByPlaceholderText('http://127.0.0.1:3001'), {
            target: { value: 'http://127.0.0.1:3002' },
        });
        fireEvent.click(screen.getByText('Hubungkan WhatsApp'));

        await waitFor(() =>
            expect(mocks.toastError).toHaveBeenCalledWith(
                'Simpan pengaturan dulu agar alamat service yang baru dipakai.',
            ),
        );
        expect(mocks.httpPost).not.toHaveBeenCalled();
    });

    it('menampilkan toggle kirim struk otomatis ke WhatsApp', () => {
        render(
            <Whatsapp
                settings={{ ...settings, wa_auto_receipt: true }}
                waStatus={{ connected: true, phone: '62812', qr: null, starting: false }}
                canViewReceiptLogs
            />,
        );

        expect(screen.getByText('Kirim struk otomatis ke WhatsApp')).toBeTruthy();
        expect(screen.getByText('Log Pengiriman Struk WhatsApp')).toBeTruthy();
    });
});
