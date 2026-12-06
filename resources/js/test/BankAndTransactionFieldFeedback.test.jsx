// @vitest-environment jsdom
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import BankAccounts from '../Pages/Dashboard/Settings/BankAccounts';
import BankAccountForm from '../Pages/Dashboard/Settings/BankAccountForm';
import TransactionFields from '../Pages/Dashboard/Settings/TransactionFields';

const mocks = vi.hoisted(() => ({
    pageProps: {},
    routerDelete: vi.fn(),
    routerPatch: vi.fn(),
    routerPost: vi.fn(),
    routerPut: vi.fn(),
    formPost: vi.fn(),
    formErrors: {},
    httpPost: vi.fn(),
    toastSuccess: vi.fn(),
    toastError: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        router: {
            delete: mocks.routerDelete,
            patch: mocks.routerPatch,
            post: mocks.routerPost,
            put: mocks.routerPut,
        },
        usePage: () => ({ props: mocks.pageProps }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (key, value) =>
                setDataState((previous) => ({ ...previous, [key]: value }));

            return {
                data,
                setData,
                post: mocks.formPost,
                transform: () => {},
                processing: false,
                errors: mocks.formErrors,
            };
        },
    };
});

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Services/http', () => ({ post: mocks.httpPost }));

vi.mock('react-hot-toast', () => ({
    default: { success: mocks.toastSuccess, error: mocks.toastError },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);

const bankAccounts = [
    { id: 1, bank_name: 'BCA', account_number: '111', account_name: 'Toko', is_active: true },
    { id: 2, bank_name: 'Mandiri', account_number: '222', account_name: 'Toko', is_active: true },
];

function setPageProps(flash = {}) {
    mocks.pageProps = {
        flash,
        errors: {},
        auth: { super: true, permissions: {} },
        security: { stepUpFreshUntil: null },
    };
}

async function confirmPassword(label = /konfirmasi/i) {
    fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
        target: { value: 'password' },
    });
    fireEvent.click(screen.getByRole('button', { name: label }));
}

beforeEach(() => {
    vi.clearAllMocks();
    mocks.formErrors = {};
    setPageProps();
});

describe('Rekening bank: info berhasil/gagal (poin 7)', () => {
    it('menampilkan toast dari flash sukses dan flash error', () => {
        setPageProps({ success: 'Rekening bank berhasil ditambahkan.' });
        const { unmount } = render(<BankAccounts bankAccounts={bankAccounts} />);
        expect(mocks.toastSuccess).toHaveBeenCalledWith(
            'Rekening bank berhasil ditambahkan.',
        );
        unmount();

        setPageProps({
            error: 'Rekening bank tidak bisa dihapus karena sudah digunakan di transaksi.',
        });
        render(<BankAccounts bankAccounts={bankAccounts} />);
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Rekening bank tidak bisa dihapus karena sudah digunakan di transaksi.',
        );
    });

    it('toggle gagal (password salah) menampilkan toast error', async () => {
        render(<BankAccounts bankAccounts={bankAccounts} />);

        fireEvent.click(screen.getAllByRole('switch')[0]);
        await confirmPassword();
        expect(mocks.routerPatch).toHaveBeenCalledOnce();

        const options = mocks.routerPatch.mock.calls[0][2];
        act(() =>
            options.onError({
                current_password: 'Password yang dimasukkan salah.',
            }),
        );
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Password yang dimasukkan salah.',
        );
        expect(
            screen.getByText('Password yang dimasukkan salah.'),
        ).toBeInTheDocument();
    });

    it('hapus gagal menampilkan toast error', async () => {
        render(<BankAccounts bankAccounts={bankAccounts} />);

        fireEvent.click(screen.getByRole('button', { name: 'Hapus BCA' }));
        fireEvent.click(screen.getByRole('button', { name: 'Hapus' }));
        await confirmPassword(/konfirmasi & hapus/i);
        expect(mocks.routerDelete).toHaveBeenCalledOnce();

        const options = mocks.routerDelete.mock.calls[0][1];
        act(() => options.onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal menghapus rekening bank.',
        );
    });

    it('urutan gagal menampilkan toast error dan urutan kembali semula', async () => {
        mocks.httpPost.mockRejectedValueOnce({
            errors: { order: ['Urutan rekening tidak lengkap.'] },
            message: 'Urutan rekening tidak lengkap.',
        });
        const { container } = render(<BankAccounts bankAccounts={bankAccounts} />);

        fireEvent.keyDown(
            screen.getByRole('button', { name: /seret untuk mengurutkan bca/i }),
            { key: 'ArrowDown' },
        );
        await confirmPassword(/konfirmasi & simpan/i);

        await waitFor(() =>
            expect(mocks.toastError).toHaveBeenCalledWith(
                'Urutan rekening tidak lengkap.',
            ),
        );
        await waitFor(() =>
            expect(
                [...container.querySelectorAll('[data-bank-id]')].map((row) =>
                    Number(row.getAttribute('data-bank-id')),
                ),
            ).toEqual([1, 2]),
        );
    });

    it.each([
        ['tambah', null, 'Nama bank wajib diisi.'],
        [
            'edit',
            { id: 1, bank_name: 'BCA', account_number: '111', account_name: 'Toko', is_active: true },
            'Nomor rekening wajib diisi.',
        ],
    ])('form %s gagal validasi menampilkan toast error', async (_label, bankAccount, message) => {
        render(<BankAccountForm bankAccount={bankAccount} />);

        fireEvent.click(
            screen.getByRole('button', {
                name: bankAccount ? /update/i : /common\.buttons\.save/i,
            }),
        );
        await confirmPassword(/konfirmasi & simpan/i);
        expect(mocks.formPost).toHaveBeenCalledOnce();

        const options = mocks.formPost.mock.calls[0][1];
        act(() => options.onError({ bank_name: message }));
        expect(mocks.toastError).toHaveBeenCalledWith(message);
    });
});

describe('Kolom transaksi: info berhasil/gagal (poin 8)', () => {
    const fields = [
        { id: 1, name: 'Diskon', type: 'subtract', value_mode: 'both', is_visible: true },
        { id: 2, name: 'Biaya Layanan', type: 'add', value_mode: 'both', is_visible: true },
    ];
    const can = { create: true, update: true, delete: true, reorder: true };

    it('menampilkan toast dari flash sukses dan flash error', () => {
        setPageProps({ success: 'Kolom transaksi berhasil ditambahkan.' });
        const { unmount } = render(<TransactionFields fields={fields} can={can} />);
        expect(mocks.toastSuccess).toHaveBeenCalledWith(
            'Kolom transaksi berhasil ditambahkan.',
        );
        unmount();

        setPageProps({ error: 'Kolom transaksi tidak dapat dipindahkan ke atas.' });
        render(<TransactionFields fields={fields} can={can} />);
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Kolom transaksi tidak dapat dipindahkan ke atas.',
        );
    });

    it('tambah dan edit gagal validasi menampilkan toast + error field', () => {
        render(<TransactionFields fields={fields} can={can} />);

        fireEvent.click(screen.getByRole('button', { name: /tambah kolom/i }));
        fireEvent.click(screen.getByRole('button', { name: 'Simpan' }));
        expect(mocks.routerPost).toHaveBeenCalledOnce();
        act(() =>
            mocks.routerPost.mock.calls[0][2].onError({
                name: 'Nama kolom wajib diisi.',
            }),
        );
        expect(mocks.toastError).toHaveBeenCalledWith('Nama kolom wajib diisi.');
        expect(screen.getByText('Nama kolom wajib diisi.')).toBeInTheDocument();

        fireEvent.click(screen.getAllByRole('button', { name: 'Ubah' })[0]);
        fireEvent.click(screen.getByRole('button', { name: 'Simpan' }));
        expect(mocks.routerPut).toHaveBeenCalledOnce();
        act(() => mocks.routerPut.mock.calls[0][2].onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal memperbarui kolom transaksi.',
        );
    });

    it('hapus, naik, dan turun gagal menampilkan toast error', () => {
        render(<TransactionFields fields={fields} can={can} />);

        fireEvent.click(screen.getAllByRole('button', { name: 'Turun' })[0]);
        expect(mocks.routerPost).toHaveBeenCalledOnce();
        act(() => mocks.routerPost.mock.calls[0][2].onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal memindahkan kolom transaksi ke bawah.',
        );

        fireEvent.click(screen.getAllByRole('button', { name: 'Naik' })[1]);
        expect(mocks.routerPost).toHaveBeenCalledTimes(2);
        act(() => mocks.routerPost.mock.calls[1][2].onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal memindahkan kolom transaksi ke atas.',
        );

        fireEvent.click(screen.getAllByRole('button', { name: 'Hapus' })[0]);
        const hapusButtons = screen.getAllByRole('button', { name: 'Hapus' });
        fireEvent.click(hapusButtons[hapusButtons.length - 1]);
        expect(mocks.routerDelete).toHaveBeenCalledOnce();
        act(() => mocks.routerDelete.mock.calls[0][1].onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal menghapus kolom transaksi.',
        );
    });
});
