// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SettleBillModal from '../Components/DineIn/SettleBillModal';

const mocks = vi.hoisted(() => ({
    routerPost: vi.fn(),
    toastError: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: { post: (...args) => mocks.routerPost(...args) },
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: mocks.toastError },
}));

vi.mock('@/Components/UI/Modal', () => ({
    default: ({ open, children }) => (open ? <div>{children}</div> : null),
}));
vi.mock('@/Components/POS/NumpadModal', () => ({ default: () => null }));

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

function renderModal(items) {
    return render(
        <SettleBillModal
            show
            bill={{
                id: 1,
                sequence: 1,
                status: 'open',
                subtotal: items.length ? 10000 : 0,
                items,
            }}
            defaultPaymentGateway="qris"
            onClose={vi.fn()}
        />,
    );
}

describe('Submit bayar bill tanpa item', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('bill tanpa item ditolak di frontend dengan pesan jelas, tanpa request ke server', () => {
        renderModal([]);

        fireEvent.click(screen.getByRole('button', { name: 'Bayar' }));

        expect(mocks.toastError).toHaveBeenCalledWith('Meja belum memiliki item.');
        expect(mocks.routerPost).not.toHaveBeenCalled();
    });

    it('penolakan server ditampilkan apa adanya, bukan pesan generik', () => {
        renderModal([
            { id: 1, qty: 1, price: 10000, voided_at: null },
        ]);

        fireEvent.click(screen.getByRole('button', { name: 'Bayar' }));

        expect(mocks.routerPost).toHaveBeenCalledTimes(1);
        const [, , options] = mocks.routerPost.mock.calls[0];
        options.onError({ bill: 'Bill tidak memiliki item aktif.' });

        expect(mocks.toastError).toHaveBeenCalledWith('Bill tidak memiliki item aktif.');
    });
});
