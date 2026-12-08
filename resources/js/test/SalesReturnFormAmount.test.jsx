// @vitest-environment jsdom
import { useCallback, useState } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import SalesReturnForm from '../Pages/Dashboard/SalesReturns/Form';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children }) => <a href="#">{children}</a>,
    router: { post: vi.fn() },
    useForm: (initial) => {
        const [data, setDataState] = useState(initial);
        const setData = useCallback((key, value) => {
            if (typeof key === 'object') {
                setDataState(key);
            } else {
                setDataState((current) => ({ ...current, [key]: value }));
            }
        }, []);

        return {
            data,
            setData,
            errors: {},
            processing: false,
            isDirty: false,
            post: vi.fn(),
            patch: vi.fn(),
        };
    },
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

globalThis.route = (name) => `/${name}`;

function renderForm(detail) {
    return render(
        <SalesReturnForm
            title="Buat Retur Penjualan"
            transaction={{
                invoice: 'TRX-TEST',
                created_at: new Date().toISOString(),
                customer: null,
                payment_method: 'cash',
                payment_status: 'paid',
                grand_total: detail.price,
                receivable: null,
                details: [detail],
            }}
            submitRoute="/sales-returns"
        />,
    );
}

const detailDuaProduk = {
    id: 1,
    qty: 2,
    // transaction_details.price adalah total baris: 2 x Rp9.000.
    price: 18000,
    returned_completed_qty: 0,
    remaining_returnable_qty: 2,
    draft_item: null,
    product: { title: 'Ayam Crispy Original', barcode: 'SKU-1', sku: 'SKU-1' },
};

describe('Nominal retur penjualan', () => {
    it('qty retur 1 dari 2 produk sama menampilkan harga satuan Rp9.000', () => {
        renderForm(detailDuaProduk);

        fireEvent.change(
            screen.getByLabelText('Qty retur Ayam Crispy Original'),
            { target: { value: '1' } },
        );

        expect(screen.getAllByText(/9\.000/).length).toBeGreaterThan(0);
        expect(screen.queryByText(/36\.000/)).not.toBeInTheDocument();
    });

    it('qty retur 2 dari 2 produk sama menampilkan total baris Rp18.000, bukan Rp36.000', () => {
        renderForm(detailDuaProduk);

        fireEvent.change(
            screen.getByLabelText('Qty retur Ayam Crispy Original'),
            { target: { value: '2' } },
        );

        expect(screen.getAllByText(/18\.000/).length).toBeGreaterThan(0);
        expect(screen.queryByText(/36\.000/)).not.toBeInTheDocument();
    });

    it('retur lanjutan setelah 1 selesai tetap proporsional terhadap total baris', () => {
        renderForm({
            ...detailDuaProduk,
            qty: 3,
            price: 10000,
            returned_completed_qty: 1,
            remaining_returnable_qty: 2,
        });

        fireEvent.change(
            screen.getByLabelText('Qty retur Ayam Crispy Original'),
            { target: { value: '1' } },
        );

        // Kumulatif: round(10000*2/3) - round(10000*1/3) = 6667 - 3333 = 3334.
        expect(screen.getAllByText(/3\.334/).length).toBeGreaterThan(0);
    });
});
