// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import WhatsappLogs from '../Pages/Dashboard/Settings/WhatsappLogs';

const mocks = vi.hoisted(() => ({
    routerGet: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, ...props }) => <a href={href} {...props}>{children}</a>,
    router: { get: (...args) => mocks.routerGet(...args) },
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key) => (key === 'common.buttons.search' ? 'Cari' : key),
    }),
}));

globalThis.route = (name) => `/${name}`;

const logs = {
    data: [
        {
            id: 1,
            created_at: '2026-12-09T03:00:00+07:00',
            transaction: { invoice: 'DCC-TEST1' },
            customer: { name: 'Pelanggan WA' },
            target_phone: '6281234567890',
            type: 'automatic',
            status: 'success',
            response: 'Gambar terkirim.',
        },
    ],
    links: [],
    total: 1,
    current_page: 1,
    per_page: 25,
};

describe('WhatsappLogs filter seperti riwayat transaksi', () => {
    beforeEach(() => {
        mocks.routerGet.mockClear();
    });

    it('panel filter tertutup dulu, tombol Filter membuka dropdown status/jenis', () => {
        render(<WhatsappLogs logs={logs} filters={{}} />);

        expect(screen.queryByLabelText('Filter status pengiriman')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Filter/ }));

        expect(screen.getByLabelText('Filter status pengiriman')).toBeInTheDocument();
        expect(screen.getByLabelText('Filter jenis pengiriman')).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Invoice / nomor / pelanggan')).toBeInTheDocument();
    });

    it('Cari menerapkan draft filter sekaligus', () => {
        render(<WhatsappLogs logs={logs} filters={{}} />);

        fireEvent.click(screen.getByRole('button', { name: /Filter/ }));
        fireEvent.change(screen.getByPlaceholderText('Invoice / nomor / pelanggan'), {
            target: { value: 'DCC-TEST1' },
        });
        fireEvent.click(screen.getByLabelText('Filter status pengiriman'));
        fireEvent.click(screen.getByRole('option', { name: 'Gagal' }));
        fireEvent.click(screen.getByRole('button', { name: /Cari/ }));

        expect(mocks.routerGet).toHaveBeenCalledWith(
            '/settings.whatsapp.logs',
            expect.objectContaining({ search: 'DCC-TEST1', status: 'failed' }),
            expect.anything(),
        );
    });

    it('filter aktif menampilkan tombol reset X dan reset mengosongkan filter', () => {
        render(
            <WhatsappLogs
                logs={logs}
                filters={{ status: 'failed', type: 'manual', search: '', start_date: '', end_date: '' }}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Filter/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Reset filter' }));

        expect(mocks.routerGet).toHaveBeenCalledWith(
            '/settings.whatsapp.logs',
            { search: '', status: '', type: '', start_date: '', end_date: '' },
            expect.anything(),
        );
    });
});
