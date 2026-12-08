// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Index from '../Pages/Dashboard/DineIn/Tables/Index';

const mocks = vi.hoisted(() => ({
    routerPatch: vi.fn(),
    routerGet: vi.fn(),
    routerDelete: vi.fn(),
    formPatch: vi.fn(),
    formPost: vi.fn(),
    toastSuccess: vi.fn(),
    toastError: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => ({ props: { flash: {} } }),
    router: {
        patch: (...args) => mocks.routerPatch(...args),
        get: (...args) => mocks.routerGet(...args),
        delete: (...args) => mocks.routerDelete(...args),
    },
    useForm: () => ({
        data: {
            dine_area_id: '',
            name: '',
            capacity: 4,
            shape: 'square',
            pos_x: 0,
            pos_y: 0,
            sort_order: 0,
            is_active: true,
        },
        setData: vi.fn(),
        post: (...args) => mocks.formPost(...args),
        patch: (...args) => mocks.formPatch(...args),
        processing: false,
        errors: {},
        reset: vi.fn(),
    }),
}));

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

vi.mock('react-hot-toast', () => ({
    default: { success: mocks.toastSuccess, error: mocks.toastError },
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));
vi.mock('@/Components/UI/PageHeader', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/TableFilters', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/TableFormModal', () => ({ default: () => null }));
vi.mock('@/Components/UI/ConfirmDialog', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/OpenTableModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/BillDrawer', () => ({ default: () => null }));

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

// jsdom tidak punya konstruktor PointerEvent: fireEvent.pointer* membuat
// Event biasa tanpa clientX/clientY. Polyfill minimal supaya koordinat
// seret bisa diuji (browser asli selalu mengirimkannya).
if (typeof globalThis.PointerEvent === 'undefined') {
    globalThis.PointerEvent = class PointerEvent extends MouseEvent {
        constructor(type, init = {}) {
            super(type, init);
            this.pointerId = init.pointerId ?? 0;
            this.pointerType = init.pointerType ?? 'mouse';
            this.isPrimary = init.isPrimary ?? true;
        }
    };
}

const tables = [
    {
        id: 7,
        name: 'SMB-002',
        shape: 'square',
        pos_x: 0,
        pos_y: 0,
        capacity: 4,
        sort_order: 0,
        is_active: true,
        dine_area_id: 1,
        area: { name: 'Front' },
    },
];

function renderIndex() {
    const utils = render(
        <Index
            tables={tables}
            areas={[{ id: 1, name: 'Front' }]}
            sessions={[]}
            customers={[]}
            paymentGateways={[]}
            defaultPaymentGateway="cash"
            bankAccounts={[]}
            transactionFields={[]}
            filters={{}}
        />,
    );
    const svg = utils.container.querySelector('svg');
    // jsdom tidak punya layout: tetapkan ukuran denah 1000x600 (sel 40px).
    svg.getBoundingClientRect = () => ({
        left: 0, top: 0, width: 1000, height: 600,
        right: 1000, bottom: 600, x: 0, y: 0, toJSON: () => ({}),
    });
    return utils;
}

function dragTableToMiddle() {
    const shape = screen.getByRole('button', { name: /SMB-002, aktif/i });
    fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
    fireEvent.pointerMove(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });
    fireEvent.pointerUp(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });
}

describe('Seret meja mengirim posisi baru ke server (Index handleMoveTable)', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('seret meja memanggil router.patch dengan koordinat sel di bawah kursor, bukan data form kosong', () => {
        renderIndex();
        dragTableToMiddle();

        expect(mocks.routerPatch).toHaveBeenCalledTimes(1);
        const [url, payload, options] = mocks.routerPatch.mock.calls[0];
        expect(url).toContain('dine-tables.update');
        // Sel di bawah kursor: floor(220/40)=5, floor(140/40)=3.
        expect(payload).toEqual({
            dine_area_id: 1,
            name: 'SMB-002',
            capacity: 4,
            shape: 'square',
            pos_x: 5,
            pos_y: 3,
            sort_order: 0,
            is_active: true,
            // Seret punya toast sendiri; server tidak ikut flash sukses
            // agar toast "Meja berhasil diperbarui." tidak tampil dobel.
            silent: true,
        });
        expect(options.preserveScroll).toBe(true);
        expect(typeof options.onSuccess).toBe('function');
        expect(typeof options.onError).toBe('function');
        // Regresi bug lama: patch() dari useForm selalu mengirim data form
        // (name: "", pos_x: 0, pos_y: 0) dan mengabaikan opsi `data`,
        // sehingga seret gagal validasi 422 secara diam-diam dan meja
        // kembali ke posisi semula. Seret tidak boleh lagi memakai useForm.
        expect(mocks.formPatch).not.toHaveBeenCalled();
    });

    it('sukses PATCH menampilkan toast posisi diperbarui, gagal menampilkan toast error', () => {
        renderIndex();
        dragTableToMiddle();

        const [, , options] = mocks.routerPatch.mock.calls[0];
        options.onSuccess();
        expect(mocks.toastSuccess).toHaveBeenCalledWith('Posisi meja diperbarui.');
        options.onError();
        expect(mocks.toastError).toHaveBeenCalledWith('Gagal memindahkan meja.');
    });
});
