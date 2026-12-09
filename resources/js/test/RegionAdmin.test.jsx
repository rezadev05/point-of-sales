// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Regions from '../Pages/Dashboard/Settings/Regions';
import Menu from '../Utils/Menu';

const mocks = vi.hoisted(() => ({
    pageProps: {},
    routerGet: vi.fn(),
    routerPost: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    usePage: () => ({ props: mocks.pageProps }),
    router: {
        get: mocks.routerGet,
        post: mocks.routerPost,
        put: vi.fn(),
        delete: vi.fn(),
    },
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name, params) =>
    params ? `/${name}/${JSON.stringify(params)}` : `/${name}`;

const baseProps = {
    level: 'province',
    levelLabel: 'Provinsi',
    childLevel: 'regency',
    childLabel: 'Kabupaten/Kota',
    parent: null,
    breadcrumb: [],
    items: {
        data: [
            { code: '32', name: 'JAWA BARAT', children_count: 27, customers_count: 3 },
            { code: '33', name: 'JAWA TENGAH', children_count: 35, customers_count: 0 },
        ],
        total: 2,
        links: [],
    },
    filters: { search: '', parent: null },
};

describe('Regions admin page', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.pageProps = {
            flash: {},
            auth: {
                permissions: {
                    'regions-access': true,
                    'regions-create': true,
                    'regions-update': true,
                    'regions-delete': true,
                },
            },
        };
    });

    it('lists regions and navigates to children', () => {
        render(<Regions {...baseProps} />);

        expect(screen.getByText('JAWA BARAT')).toBeTruthy();
        expect(screen.getByText(/27 kabupaten\/kota/)).toBeTruthy();
        expect(screen.getByText(/dipakai 3 pelanggan/)).toBeTruthy();

        fireEvent.click(screen.getAllByText('Lihat Kabupaten/Kota')[0]);
        expect(mocks.routerGet).toHaveBeenCalledWith(
            '/regions.index',
            { level: 'regency', parent: '32' },
            expect.anything(),
        );
    });

    it('hides create/edit/delete actions without permissions', () => {
        mocks.pageProps = {
            flash: {},
            auth: { permissions: { 'regions-access': true } },
        };

        render(<Regions {...baseProps} />);

        expect(screen.queryByText('Tambah Provinsi')).toBeNull();
        expect(screen.queryByLabelText('Edit JAWA BARAT')).toBeNull();
        expect(screen.queryByLabelText('Hapus JAWA BARAT')).toBeNull();
    });
});

describe('Menu regions item', () => {
    it('shows Data Wilayah only with regions-access permission', () => {
        mocks.pageProps = {
            auth: { permissions: { 'regions-access': true } },
        };
        const withPermission = Menu()
            .flatMap((section) => section.details)
            .find((item) => item.href === '/regions.index');
        expect(withPermission.permissions).toBe(true);

        mocks.pageProps = { auth: { permissions: {} } };
        const withoutPermission = Menu()
            .flatMap((section) => section.details)
            .find((item) => item.href === '/regions.index');
        expect(withoutPermission.permissions).toBe(false);
    });
});
