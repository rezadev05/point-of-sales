// @vitest-environment jsdom
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Payment from '../Pages/Dashboard/Settings/Payment';
import toast from 'react-hot-toast';

const mocks = vi.hoisted(() => ({
    put: vi.fn(),
    transformed: null,
    errors: {},
    flash: {},
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        usePage: () => ({
            props: {
                flash: mocks.flash,
                auth: { super: true, permissions: {} },
            },
        }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (keyOrUpdater, value) => {
                setDataState((previous) =>
                    typeof keyOrUpdater === 'function'
                        ? keyOrUpdater(previous)
                        : { ...previous, [keyOrUpdater]: value },
                );
            };

            return {
                data,
                setData,
                transform: (callback) => {
                    mocks.transformed = callback(data);
                },
                put: mocks.put,
                processing: false,
                errors: mocks.errors,
                clearErrors: () => {
                    mocks.errors = {};
                },
            };
        },
    };
});

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

globalThis.route = (name) => `/${name}`;

function renderPayment() {
    return render(
        <Payment
            setting={{ default_gateway: 'cash' }}
            supportedGateways={[{ value: 'cash', label: 'Tunai' }]}
            webhookUrls={{ midtrans: 'https://example.test/midtrans', xendit: 'https://example.test/xendit' }}
        />,
    );
}

describe('Payment settings password dialog', () => {
    it('opens a password dialog on save, keeps it open on wrong password, and closes on success', async () => {
        mocks.put.mockClear();
        toast.success.mockClear();
        toast.error.mockClear();
        mocks.errors = {};
        mocks.flash = {};
        renderPayment();

        // Klik Simpan membuka dialog, belum mengirim apa pun.
        fireEvent.click(screen.getByRole('button', { name: /simpan konfigurasi/i }));
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(screen.getByText('Konfirmasi Password')).toBeInTheDocument();
        expect(mocks.put).not.toHaveBeenCalled();

        // Batal menutup dialog tanpa menyimpan.
        fireEvent.click(screen.getByRole('button', { name: 'Batal' }));
        await waitFor(() =>
            expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument(),
        );
        expect(mocks.put).not.toHaveBeenCalled();

        // Buka lagi, isi password, konfirmasi: satu kali kirim.
        fireEvent.click(screen.getByRole('button', { name: /simpan konfigurasi/i }));
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password-salah' },
        });
        fireEvent.click(screen.getByRole('button', { name: /konfirmasi & simpan/i }));
        expect(mocks.put).toHaveBeenCalledOnce();
        expect(mocks.put.mock.calls[0][0]).toBe('/settings.payments.update');
        expect(mocks.transformed.current_password).toBe('password-salah');

        // Password salah: error tampil di dialog dan dialog tetap terbuka.
        mocks.errors = { current_password: 'Password yang dimasukkan salah.' };
        act(() => mocks.put.mock.calls[0][1].onError(mocks.errors));
        expect(screen.getByText('Konfirmasi Password')).toBeInTheDocument();
        expect(screen.getByText('Password yang dimasukkan salah.')).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Password akun Anda')).toHaveValue('');
        expect(toast.error).not.toHaveBeenCalled();

        // Coba lagi dengan password benar: sukses menutup dialog.
        mocks.errors = {};
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password' },
        });
        fireEvent.click(screen.getByRole('button', { name: /konfirmasi & simpan/i }));
        expect(mocks.put).toHaveBeenCalledTimes(2);
        act(() => mocks.put.mock.calls[1][1].onSuccess());
        await waitFor(() =>
            expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument(),
        );
    });

    it('renders the payment gateway form full width and toasts save success flash', () => {
        toast.success.mockClear();
        mocks.flash = { success: 'Konfigurasi payment gateway berhasil disimpan.' };
        const { container } = renderPayment();

        const form = container.querySelector('form');
        expect(form).toHaveClass('w-full');
        expect(form).not.toHaveClass('max-w-3xl');
        expect(toast.success).toHaveBeenCalledWith(
            'Konfigurasi payment gateway berhasil disimpan.',
        );
        mocks.flash = {};
    });

    it('renders every gateway section with enabled inputs when Midtrans and Xendit are active', () => {
        const { container } = render(
            <Payment
                setting={{
                    default_gateway: 'midtrans',
                    midtrans_enabled: true,
                    midtrans_client_key: 'SB-Mid-client-xxx',
                    midtrans_production: false,
                    xendit_enabled: true,
                    xendit_public_key: 'xnd_public_development_xxx',
                    xendit_production: false,
                }}
                supportedGateways={[
                    { value: 'cash', label: 'Tunai' },
                    { value: 'midtrans', label: 'Midtrans' },
                    { value: 'xendit', label: 'Xendit' },
                ]}
                webhookUrls={{
                    midtrans: 'https://example.test/midtrans',
                    xendit: 'https://example.test/xendit',
                }}
            />,
        );

        // Semua card harus ada di DOM dan bisa di-scroll ke bawah:
        // Midtrans, Xendit, Webhook URLs, dan tombol simpan.
        expect(screen.getByText('Midtrans Snap')).toBeInTheDocument();
        expect(screen.getByText('Xendit Invoice')).toBeInTheDocument();
        expect(screen.getByText(/Webhook URLs/)).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /simpan konfigurasi/i }),
        ).toBeInTheDocument();

        // Input gateway aktif tidak boleh disabled/tertutupi.
        expect(screen.getByLabelText('Server Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Client Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Secret Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Public Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Callback Token')).not.toBeDisabled();
        expect(screen.getAllByText('Mode Produksi')).toHaveLength(2);

        // Form tetap full width (bukan dibatasi max-w).
        expect(container.querySelector('form')).toHaveClass('w-full');
    });

    it('toasts a failure notification on validation error', async () => {
        mocks.put.mockClear();
        toast.error.mockClear();
        mocks.errors = {};
        mocks.flash = {};
        renderPayment();

        fireEvent.click(screen.getByRole('button', { name: /simpan konfigurasi/i }));
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password' },
        });
        fireEvent.click(screen.getByRole('button', { name: /konfirmasi & simpan/i }));
        expect(mocks.put).toHaveBeenCalledOnce();

        act(() =>
            mocks.put.mock.calls[0][1].onError({
                default_gateway: 'Gateway default harus dalam kondisi aktif.',
            }),
        );
        expect(toast.error).toHaveBeenCalledWith(
            'Gateway default harus dalam kondisi aktif.',
        );
        await waitFor(() =>
            expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument(),
        );
    });
});
