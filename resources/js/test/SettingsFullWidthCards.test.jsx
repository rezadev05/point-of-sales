// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Outlets from '../Pages/Dashboard/Settings/Outlets/Index';
import Units from '../Pages/Dashboard/Settings/Units';
import Warehouses from '../Pages/Dashboard/Settings/Warehouses';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn() },
    usePage: () => ({
        props: {
            flash: {},
            auth: { super: true, permissions: {} },
            security: {},
        },
    }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Hooks/usePasswordConfirm', () => ({
    usePasswordConfirm: () => ({
        confirmWithPassword: vi.fn(),
        passwordConfirmDialog: null,
    }),
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key) =>
            ({
                'common.buttons.save': 'Simpan',
                'common.buttons.saveChanges': 'Simpan Perubahan',
                'common.buttons.cancel': 'Batal',
            })[key] || key,
    }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);

function expectFullWidthCardWrapper(container) {
    const wrapper = container.querySelector('.space-y-6');

    expect(wrapper).not.toBeNull();
    expect(wrapper).toHaveClass('w-full');
    expect(wrapper.className).not.toMatch(/max-w-/);
}

describe('Settings cards full width (poin 8, 9, 10)', () => {
    it('poin 8: card Gudang full width tanpa batas max-w', () => {
        const { container } = render(
            <Warehouses
                warehouses={[
                    {
                        id: 1,
                        name: 'Gudang Utama',
                        code: 'PUSAT',
                        type: 'main',
                        address: '',
                        phone: '',
                        is_active: true,
                        sort_order: 0,
                    },
                ]}
            />,
        );

        expect(screen.getByText('Daftar Gudang (1)')).toBeInTheDocument();
        expectFullWidthCardWrapper(container);
    });

    it('poin 9: card Outlet full width dan Website selebar Alamat', () => {
        const { container } = render(
            <Outlets
                outlets={[
                    {
                        id: 1,
                        name: 'Outlet A',
                        code: 'A',
                        is_active: true,
                        is_sales_enabled: true,
                        warehouses: [{ name: 'Gudang A' }],
                    },
                ]}
            />,
        );

        expect(screen.getByText('Outlet A')).toBeInTheDocument();
        expectFullWidthCardWrapper(container);

        fireEvent.click(
            screen.getByRole('button', { name: /tambah outlet/i }),
        );

        const websiteField = screen.getByLabelText('Website / Sosmed')
            .parentElement;
        const addressField = screen.getByLabelText('Alamat').parentElement;

        // Website membentang dua kolom grid form, sama lebarnya dengan
        // Alamat yang berada di luar grid (lebar penuh form).
        expect(websiteField).toHaveClass('sm:col-span-2');
        expect(websiteField.parentElement).toHaveClass('sm:grid-cols-2');
        expect(addressField.parentElement.tagName).toBe('FORM');
    });

    it('poin 10: card Satuan full width tanpa batas max-w', () => {
        const { container } = render(
            <Units
                units={[
                    {
                        id: 1,
                        name: 'Pieces',
                        code: 'PCS',
                        symbol: 'pcs',
                        products_count: 0,
                    },
                ]}
            />,
        );

        expect(screen.getByText('Daftar Satuan (1)')).toBeInTheDocument();
        expectFullWidthCardWrapper(container);
    });
});
