// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ProductForm from '../Components/Products/ProductForm';

const postMock = vi.hoisted(() => vi.fn());
const transformMock = vi.hoisted(() => ({ fn: null }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        router: { get: vi.fn(), delete: vi.fn() },
        usePage: () => ({ props: { errors: {} } }),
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
                post: postMock,
                processing: false,
                transform: (fn) => {
                    transformMock.fn = fn;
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

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

// Layout/modal hanya dipakai sebagai pembungkus; mock agar import
// halaman daftar tidak menarik Navbar/i18n ke test ini.
vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => children,
}));

vi.mock('@/Components/Barcode/BarcodePrintModal', () => ({
    default: () => null,
}));

globalThis.route = (name, id) => `/${name}${id ? `/${id}` : ''}`;

const product = {
    id: 48,
    image: null,
    barcode: '',
    sku: 'AYAM-ORIGINAL',
    title: 'Ayam Crispy Original',
    category_id: 1,
    description: '',
    buy_price: 8000,
    sell_price: 13000,
    stock: 10,
    min_stock: 0,
    max_stock: 0,
    tax_type: 'exclusive',
    tax_rate: 0,
    is_composite: false,
    track_stock: true,
    components: [],
    units: [
        {
            id: 1,
            pivot: {
                is_base: true,
                conversion_factor: 1,
                sell_price: 13000,
                barcode: '',
            },
        },
    ],
};

function renderEditForm(productOverrides = {}) {
    return render(
        <ProductForm
            mode="edit"
            categories={[{ id: 1, name: 'Makanan' }]}
            product={{ ...product, ...productOverrides }}
            products={[]}
            units={[
                { id: 1, code: 'PCS', symbol: 'pcs' },
                { id: 2, code: 'KARTON', symbol: 'karton' },
            ]}
            modifierGroups={[]}
        />,
    );
}

describe('Product form layout (poin 11)', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        transformMock.fn = null;
    });

    it('places the barcode hint neatly under the barcode field', () => {
        renderEditForm();

        const barcode = screen.getByLabelText('Barcode');
        const hint = screen.getByText(
            'Opsional untuk menu F&B yang tidak memakai barcode.',
        );

        // Hint satu container Field dengan input barcode dan terhubung
        // lewat aria-describedby, bukan sel grid terpisah di sampingnya.
        expect(barcode.getAttribute('aria-describedby')).toContain(hint.id);
        expect(hint.parentElement).toBe(barcode.parentElement);
        expect(
            barcode.compareDocumentPosition(hint) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('renders composite and track-stock checkboxes side by side', () => {
        renderEditForm();

        const composite = screen.getByLabelText(/Produk Komposit/);
        const trackStock = screen.getByLabelText(/Lacak stok/);
        const row = composite.closest('label').parentElement;

        expect(trackStock.closest('label').parentElement).toBe(row);
        // Grid dua kolom (bukan flex-wrap): label yang panjang tidak
        // bisa mendorong checkbox kedua turun ke baris berikutnya di
        // desktop; hanya layar sangat sempit (<480px) yang menumpuk.
        expect(row.className).toContain('grid');
        expect(row.className).toContain('grid-cols-1');
        expect(row.className).toContain('min-[480px]:grid-cols-2');
        expect(row.className).not.toContain('flex-wrap');
        expect(composite.closest('label').className).toContain('min-w-0');
        expect(trackStock.closest('label').className).toContain('min-w-0');
    });

    it('gives the unit dropdown a larger proportional width', () => {
        renderEditForm();

        const unitDropdown = screen.getByLabelText('Satuan 1');
        let wrapper = unitDropdown.parentElement;
        while (wrapper && !wrapper.className.includes('xl:col-span-1')) {
            wrapper = wrapper.parentElement;
        }

        expect(wrapper).not.toBeNull();
        // Dropdown memenuhi barisnya di layar sempit dan menjadi kolom
        // terlebar (min 13rem) pada grid card Satuan di layar lebar.
        expect(wrapper.className).toContain('sm:col-span-2');
        expect(wrapper.parentElement.className).toContain(
            'xl:grid-cols-[minmax(13rem,1.5fr)',
        );
        expect(unitDropdown.className).toContain('py-2.5');
    });

    it('keeps the Satuan card neat with visible labels and aligned fields', () => {
        renderEditForm({
            units: [
                ...product.units,
                {
                    id: 2,
                    pivot: {
                        is_base: false,
                        conversion_factor: 12,
                        sell_price: 150000,
                        barcode: '',
                    },
                },
            ],
        });

        // Setiap field satuan punya label terlihat yang terhubung.
        for (const label of [
            'Satuan 1',
            'Satuan 2',
            'Konversi',
            'Harga Satuan',
            'Barcode Satuan',
        ]) {
            expect(screen.getAllByLabelText(label).length).toBeGreaterThan(0);
        }
        expect(screen.getAllByLabelText('Konversi')).toHaveLength(2);
        expect(screen.getAllByLabelText('Harga Satuan')).toHaveLength(2);
        expect(screen.getAllByLabelText('Barcode Satuan')).toHaveLength(2);

        // Tinggi semua field seragam dengan dropdown satuan.
        for (const field of [
            ...screen.getAllByLabelText('Konversi'),
            ...screen.getAllByLabelText('Harga Satuan'),
            ...screen.getAllByLabelText('Barcode Satuan'),
        ]) {
            expect(field.className).toContain('py-2.5');
        }

        // Tiap baris satuan adalah sub-card berbingkai dengan padding
        // konsisten; checkbox Dasar dan tombol hapus sejajar di baris
        // yang sama dengan barcode.
        const firstRow = screen
            .getByLabelText('Satuan 1')
            .closest('.rounded-xl');
        expect(firstRow.className).toContain('border');
        expect(firstRow.className).toContain('p-4');
        const dasar = screen.getAllByLabelText('Dasar')[0];
        const hapus = screen.getByLabelText('Hapus satuan 1');
        expect(hapus.parentElement).toBe(dasar.closest('label').parentElement);
        expect(hapus.parentElement.className).toContain('h-[42px]');
        expect(hapus.parentElement.className).toContain('items-center');
    });

    it('shows stored conversion 1.0000 as 1 and resaves it unchanged', () => {
        renderEditForm({
            units: [
                {
                    id: 1,
                    pivot: {
                        is_base: true,
                        conversion_factor: '1.0000',
                        sell_price: 13000,
                        barcode: '',
                    },
                },
                {
                    id: 2,
                    pivot: {
                        is_base: false,
                        conversion_factor: '1.5000',
                        sell_price: 19500,
                        barcode: '',
                    },
                },
            ],
        });

        const [base, karton] = screen.getAllByLabelText('Konversi');
        expect(base.value).toBe('1');
        expect(karton.value).toBe('1,5');

        // Input menerima koma maupun titik desimal.
        fireEvent.change(karton, { target: { value: '2.5' } });
        expect(karton.value).toBe('2.5');

        fireEvent.submit(base.closest('form'));
        expect(postMock).toHaveBeenCalled();
        const payload = transformMock.fn({
            units: [
                { unit_id: 1, conversion_factor: base.value },
                { unit_id: 2, conversion_factor: karton.value },
            ],
        });
        expect(payload.units[0].conversion_factor).toBe(1);
        expect(payload.units[1].conversion_factor).toBe(2.5);
    });
});
