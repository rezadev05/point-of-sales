// @vitest-environment jsdom
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SuppliersIndex from '../Pages/Dashboard/Suppliers/Index';
import ProductsIndex from '../Pages/Dashboard/Products/Index';

const mocks = vi.hoisted(() => ({
    pageProps: {},
    routerDelete: vi.fn(),
    formPost: vi.fn(),
    formPut: vi.fn(),
    nextErrors: null,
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
            get: vi.fn(),
            post: vi.fn(),
        },
        usePage: () => ({ props: mocks.pageProps }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const [errors, setErrors] = React.useState({});
            const setData = (keyOrValues, value) =>
                setDataState((previous) =>
                    typeof keyOrValues === 'object'
                        ? { ...previous, ...keyOrValues }
                        : { ...previous, [keyOrValues]: value },
                );
            const submit = (capture) => (url, options) => {
                capture(url, options);
                if (mocks.nextErrors) {
                    setErrors(mocks.nextErrors);
                    options?.onError?.(mocks.nextErrors);
                } else {
                    setErrors({});
                    options?.onSuccess?.();
                }
            };

            return {
                data,
                setData,
                post: submit(mocks.formPost),
                put: submit(mocks.formPut),
                processing: false,
                errors,
                reset: () => setDataState(initial),
                clearErrors: () => setErrors({}),
            };
        },
    };
});

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Components/Barcode/BarcodePrintModal', () => ({
    default: () => null,
}));

vi.mock('@/Components/App/Pagination', () => ({
    default: () => null,
}));

vi.mock('react-hot-toast', () => ({
    default: { success: mocks.toastSuccess, error: mocks.toastError },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key) =>
            ({
                'common.buttons.save': 'Simpan',
                'common.buttons.cancel': 'Batal',
            })[key] || key,
    }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);

const suppliers = [
    {
        id: 1,
        name: 'PT Sumber Ayam',
        phone: '081234567890',
        email: 'sumber@example.com',
        address: 'Ciamis',
    },
];

function setPageProps(flash = {}, auth = { super: true, permissions: {} }) {
    mocks.pageProps = { flash, errors: {}, auth };
}

beforeEach(() => {
    vi.clearAllMocks();
    mocks.nextErrors = null;
    setPageProps();
});

describe('Supplier: form popup dialog (poin 15)', () => {
    it('form tidak tampil inline; Tambah membuka dialog dan sukses menutupnya', async () => {
        setPageProps({ success: 'Supplier berhasil ditambahkan.' });
        render(<SuppliersIndex suppliers={suppliers} />);

        expect(mocks.toastSuccess).toHaveBeenCalledWith(
            'Supplier berhasil ditambahkan.',
        );
        expect(screen.queryByLabelText(/nama/i)).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /tambah supplier/i }));
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText(/nama/i), {
            target: { value: 'CV Baru' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Simpan' }));

        expect(mocks.formPost).toHaveBeenCalledWith(
            '/suppliers.store',
            expect.objectContaining({
                onSuccess: expect.any(Function),
                onError: expect.any(Function),
            }),
        );
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });

    it('tambah gagal validasi: dialog tetap terbuka, error field + toast tampil', () => {
        render(<SuppliersIndex suppliers={suppliers} />);
        mocks.nextErrors = { email: 'Format email tidak valid.' };

        fireEvent.click(screen.getByRole('button', { name: /tambah supplier/i }));
        fireEvent.change(screen.getByLabelText(/nama/i), {
            target: { value: 'CV Baru' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Simpan' }));

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(screen.getByText('Format email tidak valid.')).toBeInTheDocument();
        expect(mocks.toastError).toHaveBeenCalledWith('Format email tidak valid.');
    });

    it('edit membuka dialog terisi data supplier dan gagal tetap terbuka', () => {
        render(<SuppliersIndex suppliers={suppliers} />);
        mocks.nextErrors = { name: 'Nama supplier wajib diisi.' };

        fireEvent.click(
            screen.getByRole('button', { name: 'Edit PT Sumber Ayam' }),
        );
        expect(screen.getByText('Edit Supplier')).toBeInTheDocument();
        expect(screen.getByLabelText(/nama/i)).toHaveValue('PT Sumber Ayam');
        expect(screen.getByLabelText(/telepon/i)).toHaveValue('081234567890');

        fireEvent.click(screen.getByRole('button', { name: 'Update' }));
        expect(mocks.formPut).toHaveBeenCalledWith(
            '/suppliers.update/1',
            expect.any(Object),
        );
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Nama supplier wajib diisi.',
        );
    });

    it('hapus gagal dan flash error menampilkan toast error', () => {
        setPageProps({
            error: 'Supplier memiliki hutang, tidak dapat dihapus.',
        });
        render(<SuppliersIndex suppliers={suppliers} />);
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Supplier memiliki hutang, tidak dapat dihapus.',
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'Hapus PT Sumber Ayam' }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'Hapus' }));
        expect(mocks.routerDelete).toHaveBeenCalledOnce();
        act(() => mocks.routerDelete.mock.calls[0][1].onError({}));
        expect(mocks.toastError).toHaveBeenCalledWith(
            'Gagal menghapus supplier.',
        );
    });

    it('tanpa permission suppliers-access tidak ada tombol tambah/edit/hapus', () => {
        setPageProps({}, { super: false, permissions: {} });
        render(<SuppliersIndex suppliers={suppliers} />);

        expect(
            screen.queryByRole('button', { name: /tambah supplier/i }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Edit PT Sumber Ayam' }),
        ).not.toBeInTheDocument();
        expect(screen.queryByLabelText(/nama/i)).not.toBeInTheDocument();
    });
});

describe('Produk: checkbox pilih semua (poin 14, diubah: ukuran normal)', () => {
    it('checkbox pilih semua ukuran normal dan terpusat vertikal setinggi input cari, tetap memilih semua produk', () => {
        const products = {
            data: [
                {
                    id: 1,
                    title: 'Ayam Crispy',
                    stock: 10,
                    sell_price: 13000,
                    buy_price: 8000,
                    category: { name: 'Makanan' },
                },
                {
                    id: 2,
                    title: 'Es Teh',
                    stock: 20,
                    sell_price: 3000,
                    buy_price: 1000,
                    category: { name: 'Minuman' },
                },
            ],
            total: 2,
            current_page: 1,
            per_page: 10,
            last_page: 1,
            links: [],
        };
        render(<ProductsIndex products={products} />);

        const searchInput = screen.getByPlaceholderText('Cari produk...');
        const selectAll = screen.getByLabelText('Pilih semua produk');
        expect(searchInput.className).toContain('h-11');
        // Ukuran normal (default Checkbox h-4 w-4), bukan h-11 w-11 lagi;
        // label pembungkusnya yang setinggi input (h-11) dan items-center,
        // jadi checkbox terpusat vertikal terhadap tinggi input cari.
        expect(selectAll.className).toContain('h-4');
        expect(selectAll.className).toContain('w-4');
        expect(selectAll.className).not.toContain('h-11');
        expect(selectAll.closest('label').className).toContain('h-11');
        expect(selectAll.closest('label').className).toContain('items-center');

        const rowCheckbox = screen.getByLabelText('Pilih Ayam Crispy');
        expect(rowCheckbox.className).toContain('h-6');
        expect(rowCheckbox.className).toContain('w-6');
        expect(rowCheckbox).not.toBeChecked();

        fireEvent.click(selectAll);
        expect(selectAll).toBeChecked();
        expect(rowCheckbox).toBeChecked();
        expect(screen.getByLabelText('Pilih Es Teh')).toBeChecked();
    });
});
