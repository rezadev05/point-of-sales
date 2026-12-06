// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Show from '../Pages/Dashboard/StockOpnames/Show';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        router: { get: vi.fn(), post: vi.fn(), patch: vi.fn() },
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            // setData harus stabil (seperti useForm Inertia asli),
            // kalau tidak useEffect di halaman yang depend ke setData
            // akan berputar tanpa henti.
            const setData = React.useCallback(
                (key, value) =>
                    setDataState((prev) => ({ ...prev, [key]: value })),
                [],
            );
            const patch = React.useCallback(() => {}, []);
            return {
                data,
                setData,
                patch,
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

globalThis.route = (name) => `/${name}`;

const stockOpname = {
    id: 1,
    code: 'SO-0001',
    status: 'draft',
    notes: 'Catatan awal sesi.',
    creator: { name: 'Admin' },
    created_at: new Date('2026-12-07T01:00:00+07:00').toISOString(),
    finalized_at: null,
    finalizer: null,
    items: [],
};

describe('Stock opname detail', () => {
    it('judul Catatan Sesi hanya sekali, kedua card berdampingan dan memenuhi bidang', () => {
        const { container } = render(
            <Show
                stockOpname={stockOpname}
                availableProducts={[]}
                productFilters={{ search: 'ES' }}
            />,
        );

        // Judul dobel (heading card + label Field) sudah dihapus.
        expect(screen.getAllByText('Catatan Sesi')).toHaveLength(1);
        expect(screen.getByText('Informasi Sesi')).toBeInTheDocument();

        const notesHeading = screen.getByText('Catatan Sesi');
        const notesCard = notesHeading.closest('form');
        const infoCard = screen
            .getByText('Informasi Sesi')
            .closest('div.rounded-2xl');

        // Kedua card satu baris (grid 2 kolom) dan sama-sama flex kolom
        // supaya mengisi bidang dan sama tinggi.
        expect(notesCard.parentElement).toBe(infoCard.parentElement);
        expect(notesCard.parentElement.className).toContain(
            'md:grid-cols-2',
        );
        expect(notesCard.className).toContain('flex');
        expect(infoCard.className).toContain('flex');

        // Textarea catatan memakai aria-label, bukan label dobel.
        expect(
            screen.getByLabelText('Catatan Sesi'),
        ).toBeInTheDocument();
        expect(
            container.querySelector('textarea[aria-label="Catatan Sesi"]'),
        ).not.toBeNull();
    });
});
