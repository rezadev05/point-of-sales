// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import KitchenStationsIndex from '../Pages/Dashboard/Kitchen/Stations/Index';

const routerMock = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    delete: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        router: routerMock,
        usePage: () => ({ props: { flash: {} } }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (key, value) =>
                setDataState((previous) => ({ ...previous, [key]: value }));

            return {
                data,
                setData,
                post: vi.fn(),
                patch: vi.fn(),
                clearErrors: vi.fn(),
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);

const outlets = [
    { id: 1, name: 'Outlet Pusat', code: 'PST' },
    { id: 2, name: 'Outlet Cabang', code: 'CBN' },
];

describe('Kitchen stations layout', () => {
    it('filter outlet berada di sebelah kiri tombol Tambah station dan tetap menyaring per outlet', () => {
        render(
            <KitchenStationsIndex
                outlets={outlets}
                stations={[]}
                filters={{ outlet_id: 1 }}
            />,
        );

        const outletFilter = screen.getByLabelText('Outlet');
        const addButton = screen.getByRole('button', { name: /Tambah station/ });

        expect(
            outletFilter.compareDocumentPosition(addButton) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(outletFilter).toHaveTextContent('Outlet Pusat (PST)');
        expect(screen.queryByText('Outlet')).not.toBeInTheDocument();

        const chevron = outletFilter.querySelector('[data-chevron-direction="right"]');
        expect(chevron).not.toBeNull();
        expect(outletFilter.lastElementChild).toBe(chevron);
        expect(chevron).not.toHaveClass('rotate-90');

        fireEvent.click(outletFilter);
        expect(chevron).toHaveClass('rotate-90');
        expect(outletFilter.lastElementChild).toBe(chevron);

        fireEvent.click(screen.getByRole('option', { name: 'Outlet Cabang (CBN)' }));

        expect(routerMock.get).toHaveBeenCalledWith(
            '/kitchen.stations.index',
            { outlet_id: '2' },
            { preserveState: true, preserveScroll: true },
        );
    });
});
