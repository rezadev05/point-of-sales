// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import BillDrawer from '../Components/DineIn/BillDrawer';

const mocks = vi.hoisted(() => ({
    toastError: vi.fn(),
    settleShow: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn(), delete: vi.fn() },
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: mocks.toastError },
}));

vi.mock('@/Components/UI/Drawer', () => ({
    default: ({ children, footer }) => (
        <div>
            {children}
            {footer}
        </div>
    ),
}));
vi.mock('@/Components/UI/PromptDialog', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/SplitBillModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/MergeTableModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/MoveTableModal', () => ({ default: () => null }));
vi.mock('@/Components/DineIn/SettleBillModal', () => ({
    default: ({ show }) => {
        mocks.settleShow(show);
        return show ? <div>Modal Bayar Terbuka</div> : null;
    },
}));

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

function renderDrawer(items) {
    return render(
        <BillDrawer
            session={{
                table: { name: 'Meja 1' },
                guest_count: 2,
                opened_at: new Date().toISOString(),
                bills: [
                    {
                        id: 1,
                        sequence: 1,
                        status: 'open',
                        grand_total: items.length ? 10000 : 0,
                        items,
                    },
                ],
            }}
            selectedBillId={1}
            onSelectBill={vi.fn()}
            onClose={vi.fn()}
        />,
    );
}

describe('Bayar meja tanpa item', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('klik Bayar pada meja tanpa item menampilkan pesan jelas dan tidak membuka modal bayar', () => {
        renderDrawer([]);

        fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

        expect(mocks.toastError).toHaveBeenCalledWith('Meja belum memiliki item.');
        expect(screen.queryByText('Modal Bayar Terbuka')).not.toBeInTheDocument();
    });

    it('klik Bayar pada meja yang itemnya semua void menampilkan pesan jelas', () => {
        renderDrawer([
            {
                id: 1,
                qty: 1,
                price: 10000,
                voided_at: new Date().toISOString(),
                product: { title: 'Ayam Crispy' },
                modifiers: [],
            },
        ]);

        fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

        expect(mocks.toastError).toHaveBeenCalledWith('Meja belum memiliki item.');
        expect(screen.queryByText('Modal Bayar Terbuka')).not.toBeInTheDocument();
    });

    it('klik Bayar pada meja ber-item membuka modal bayar tanpa pesan error', () => {
        renderDrawer([
            {
                id: 1,
                qty: 1,
                price: 10000,
                voided_at: null,
                product: { title: 'Ayam Crispy' },
                modifiers: [],
            },
        ]);

        fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

        expect(mocks.toastError).not.toHaveBeenCalled();
        expect(screen.getByText('Modal Bayar Terbuka')).toBeInTheDocument();
    });
});
