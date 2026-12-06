// @vitest-environment jsdom
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { usePasswordConfirm } from '../Hooks/usePasswordConfirm';

const mocks = vi.hoisted(() => ({
    stepUpFreshUntil: null,
    action: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            security: { stepUpFreshUntil: mocks.stepUpFreshUntil },
        },
    }),
}));

function Harness() {
    const { confirmWithPassword, passwordConfirmDialog } = usePasswordConfirm();

    return (
        <div>
            <button
                type="button"
                onClick={() =>
                    confirmWithPassword((password, makeCallbacks) =>
                        mocks.action(password, makeCallbacks()),
                    )
                }
            >
                Jalankan Aksi
            </button>
            {passwordConfirmDialog}
        </div>
    );
}

describe('usePasswordConfirm 30 menit', () => {
    it('langsung jalan tanpa popup selama sesi konfirmasi masih berlaku', () => {
        mocks.stepUpFreshUntil = new Date(Date.now() + 10 * 60 * 1000).toISOString();
        mocks.action.mockReset();
        render(<Harness />);

        fireEvent.click(screen.getByRole('button', { name: 'Jalankan Aksi' }));

        expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument();
        expect(mocks.action).toHaveBeenCalledOnce();
        expect(mocks.action.mock.calls[0][0]).toBe('');
    });

    it('setelah password benar, aksi berikutnya tanpa popup; kedaluwarsa di server membuka popup lagi', async () => {
        mocks.stepUpFreshUntil = null;
        mocks.action.mockReset();
        render(<Harness />);

        // Aksi pertama: popup muncul, password benar, sukses.
        fireEvent.click(screen.getByRole('button', { name: 'Jalankan Aksi' }));
        expect(screen.getByText('Konfirmasi Password')).toBeInTheDocument();
        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi' }));
        expect(mocks.action).toHaveBeenCalledOnce();
        expect(mocks.action.mock.calls[0][0]).toBe('password');
        act(() => mocks.action.mock.calls[0][1].onSuccess());
        await waitFor(() =>
            expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument(),
        );

        // Aksi kedua dalam 30 menit: tanpa popup, password kosong.
        fireEvent.click(screen.getByRole('button', { name: 'Jalankan Aksi' }));
        expect(screen.queryByText('Konfirmasi Password')).not.toBeInTheDocument();
        expect(mocks.action).toHaveBeenCalledTimes(2);
        expect(mocks.action.mock.calls[1][0]).toBe('');

        // Server menolak karena sesi kedaluwarsa: popup muncul lagi
        // dengan aksi yang sama.
        act(() =>
            mocks.action.mock.calls[1][1].onError({
                current_password: 'Password konfirmasi wajib diisi.',
            }),
        );
        expect(screen.getByText('Konfirmasi Password')).toBeInTheDocument();
        expect(screen.getByText('Password konfirmasi wajib diisi.')).toBeInTheDocument();

        fireEvent.change(screen.getByPlaceholderText('Password akun Anda'), {
            target: { value: 'password' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi' }));
        expect(mocks.action).toHaveBeenCalledTimes(3);
        expect(mocks.action.mock.calls[2][0]).toBe('password');
    });
});
