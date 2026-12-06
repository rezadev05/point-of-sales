// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ProductForm from '../Components/Products/ProductForm';

const postMock = vi.hoisted(() => vi.fn());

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
                transform: () => {},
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

function renderEditForm() {
    return render(
        <ProductForm
            mode="edit"
            categories={[{ id: 1, name: 'Makanan' }]}
            product={product}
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
        expect(row.className).toContain('flex');
        expect(row.className).toContain('flex-wrap');
    });

    it('gives the unit dropdown a larger proportional width', () => {
        renderEditForm();

        const unitDropdown = screen.getByLabelText('Satuan 1');
        let wrapper = unitDropdown.parentElement;
        while (wrapper && !wrapper.className.includes('min-w-60')) {
            wrapper = wrapper.parentElement;
        }

        expect(wrapper).not.toBeNull();
        expect(wrapper.className).toContain('flex-[2_1_15rem]');
        expect(unitDropdown.className).toContain('py-2.5');
    });

});
