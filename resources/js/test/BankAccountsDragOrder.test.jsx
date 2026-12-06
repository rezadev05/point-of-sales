// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import BankAccounts from '../Pages/Dashboard/Settings/BankAccounts';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: { delete: vi.fn(), patch: vi.fn() },
    usePage: () => ({
        props: {
            flash: {},
            auth: { super: true, permissions: {} },
        },
    }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Services/http', () => ({
    post: mocks.post,
}));

globalThis.route = (name) => `/${name}`;

const bankAccounts = [
    { id: 1, bank_name: 'BCA', account_number: '111', account_name: 'Toko', is_active: true },
    { id: 2, bank_name: 'Mandiri', account_number: '222', account_name: 'Toko', is_active: true },
    { id: 3, bank_name: 'BRI', account_number: '333', account_name: 'Toko', is_active: false },
];

function rowOrder(container) {
    return [...container.querySelectorAll('[data-bank-id]')].map((row) =>
        Number(row.getAttribute('data-bank-id')),
    );
}

describe('BankAccounts drag order', () => {
    it('drags a row, confirms password in a dialog, reverts on wrong password and cancel', async () => {
        mocks.post.mockReset();
        const { container } = render(<BankAccounts bankAccounts={bankAccounts} />);
        expect(rowOrder(container)).toEqual([1, 2, 3]);

        const dataTransfer = { setData: vi.fn(), effectAllowed: '', dropEffect: '' };
        const grip = screen.getByRole('button', { name: /seret untuk mengurutkan bca/i });
        const briRow = container.querySelector('[data-bank-id="3"]');

        // Seret BCA ke bawah BRI: urutan berubah dan dialog password muncul.
        fireEvent.dragStart(grip, { dataTransfer });
        fireEvent.dragOver(briRow, { dataTransfer, clientY: 999 });
        fireEvent.drop(briRow, { dataTransfer });
        expect(rowOrder(container)).toEqual([2, 3, 1]);
        expect(screen.getByText('Konfirmasi Password')).toBeInTheDocument();
        expect(mocks.post).not.toHaveBeenCalled();

        // Password salah: error di dialog, urutan kembali semula.
        mocks.post.mockRejectedValueOnce({
            errors: { current_password: ['Password yang dimasukkan salah.'] },
        });
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'salah' },
        });
        fireEvent.click(screen.getByRole('button', { name: /konfirmasi & simpan/i }));
        await waitFor(() =>
            expect(screen.getByText('Password yang dimasukkan salah.')).toBeInTheDocument(),
        );
        expect(rowOrder(container)).toEqual([1, 2, 3]);
        expect(mocks.post).toHaveBeenCalledWith('/settings.bank-accounts.order', {
            order: [2, 3, 1],
            current_password: 'salah',
        });

        // Coba lagi password benar: tersimpan sekali kirim, dialog tertutup.
        mocks.post.mockResolvedValueOnce({ data: { success: true } });
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password' },
        });
        fireEvent.click(screen.getByRole('button', { name: /konfirmasi & simpan/i }));
        await waitFor(() =>
            expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument(),
        );
        expect(rowOrder(container)).toEqual([2, 3, 1]);
        expect(mocks.post).toHaveBeenCalledTimes(2);

        // Sesi konfirmasi 30 menit masih berlaku: fallback keyboard
        // langsung tersimpan tanpa popup password lagi.
        mocks.post.mockResolvedValueOnce({ data: { success: true } });
        const mandiriGrip = screen.getByRole('button', {
            name: /seret untuk mengurutkan mandiri/i,
        });
        fireEvent.keyDown(mandiriGrip, { key: 'ArrowDown' });
        expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument();
        await waitFor(() => expect(mocks.post).toHaveBeenCalledTimes(3));
        expect(mocks.post).toHaveBeenLastCalledWith('/settings.bank-accounts.order', {
            order: [3, 2, 1],
            current_password: '',
        });
        expect(rowOrder(container)).toEqual([3, 2, 1]);
    });
});
