// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import TablesIndex from '../Pages/Dashboard/DineIn/Tables/Index';
import AreasIndex from '../Pages/Dashboard/DineIn/Areas/Index';

const mocks = vi.hoisted(() => ({
    routerGet: vi.fn(),
    routerPatch: vi.fn(),
    routerDelete: vi.fn(),
    toastSuccess: vi.fn(),
    toastError: vi.fn(),
    flash: {},
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        router: {
            get: (...args) => mocks.routerGet(...args),
            patch: (...args) => mocks.routerPatch(...args),
            delete: (...args) => mocks.routerDelete(...args),
        },
        usePage: () => ({ props: { flash: mocks.flash } }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (key, value) =>
                setDataState((previous) => ({ ...previous, [key]: value }));

            return {
                data,
                setData,
                post: vi.fn(),
                patch: vi.fn(),
                processing: false,
                errors: {},
                reset: vi.fn(),
            };
        },
    };
});

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

vi.mock('react-hot-toast', () => ({
    default: { success: mocks.toastSuccess, error: mocks.toastError },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));
vi.mock('@/Components/UI/PageHeader', () => ({
    default: ({ actions }) => <div>{actions}</div>,
}));
vi.mock('@/Components/DineIn/TableFilters', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/TableFormModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/OpenTableModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/BillDrawer', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/FloorMap', () => ({ default: () => null }));
vi.mock('@/Components/UI/ConfirmDialog', () => ({
    default: ({ open, onConfirm }) =>
        open ? <button onClick={onConfirm}>Konfirmasi Hapus</button> : null,
}));

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

const tables = [
    {
        id: 7,
        name: 'Meja Dibuka',
        shape: 'square',
        pos_x: 0,
        pos_y: 0,
        capacity: 4,
        sort_order: 0,
        is_active: true,
        dine_area_id: null,
        area: null,
    },
];

function renderTables() {
    return render(
        <TablesIndex
            tables={tables}
            areas={[]}
            sessions={[]}
            customers={[]}
            paymentGateways={[]}
            defaultPaymentGateway="cash"
            bankAccounts={[]}
            transactionFields={[]}
            filters={{}}
        />,
    );
}

describe('Toast hapus meja/area mengikuti flash server', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.flash = {};
    });

    it('flash error penolakan hapus meja tampil sebagai toast error, bukan sukses', () => {
        mocks.flash = {
            success: null,
            error: 'Meja memiliki riwayat sesi dan tidak dapat dihapus.',
        };
        renderTables();

        expect(mocks.toastError).toHaveBeenCalledWith(
            'Meja memiliki riwayat sesi dan tidak dapat dihapus.',
        );
        expect(mocks.toastSuccess).not.toHaveBeenCalled();
    });

    it('flash sukses hapus meja tampil sebagai toast sukses', () => {
        mocks.flash = { success: 'Meja berhasil dihapus.', error: null };
        renderTables();

        expect(mocks.toastSuccess).toHaveBeenCalledWith('Meja berhasil dihapus.');
        expect(mocks.toastError).not.toHaveBeenCalled();
    });

    it('klik hapus meja tidak menampilkan toast sukses sebelum flash server', () => {
        renderTables();

        fireEvent.click(screen.getByRole('button', { name: 'Daftar' }));
        fireEvent.click(screen.getByRole('button', { name: 'Hapus Meja Dibuka' }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Hapus' }));

        expect(mocks.routerDelete).toHaveBeenCalledTimes(1);
        const [url, options] = mocks.routerDelete.mock.calls[0];
        expect(url).toContain('dine-tables.destroy');
        // Regresi bug lama: onSuccess hardcoded toast "Meja berhasil
        // dihapus." padahal server menolak (redirect back + flash error
        // tetap kunjungan sukses bagi Inertia). Toast hasil hapus kini
        // hanya dari flash, jadi onSuccess tidak boleh men-toast sukses.
        options.onSuccess?.();
        expect(mocks.toastSuccess).not.toHaveBeenCalled();
    });

    it('flash error penolakan hapus area tampil sebagai toast error, bukan sukses', () => {
        mocks.flash = {
            success: null,
            error: 'Area memiliki meja. Hapus atau pindahkan meja terlebih dahulu.',
        };
        render(
            <AreasIndex
                areas={[
                    {
                        id: 3,
                        name: 'Indoor',
                        sort_order: 0,
                        is_active: true,
                        tables_count: 1,
                    },
                ]}
            />,
        );

        expect(mocks.toastError).toHaveBeenCalledWith(
            'Area memiliki meja. Hapus atau pindahkan meja terlebih dahulu.',
        );
        expect(mocks.toastSuccess).not.toHaveBeenCalled();
    });

    it('klik hapus area tidak menampilkan toast sukses sebelum flash server', () => {
        render(
            <AreasIndex
                areas={[
                    {
                        id: 3,
                        name: 'Indoor',
                        sort_order: 0,
                        is_active: true,
                        tables_count: 1,
                    },
                ]}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Hapus Indoor' }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Hapus' }));

        expect(mocks.routerDelete).toHaveBeenCalledTimes(1);
        const [url, options] = mocks.routerDelete.mock.calls[0];
        expect(url).toContain('dine-areas.destroy');
        options.onSuccess?.();
        expect(mocks.toastSuccess).not.toHaveBeenCalled();
    });
});
