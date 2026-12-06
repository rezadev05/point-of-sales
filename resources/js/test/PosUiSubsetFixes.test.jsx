// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import SalesReturnForm from '../Pages/Dashboard/SalesReturns/Form';
import AuditLogsIndex from '../Pages/Dashboard/AuditLogs/Index';
import Payment from '../Pages/Dashboard/Settings/Payment';
import BankAccounts from '../Pages/Dashboard/Settings/BankAccounts';
import Store from '../Pages/Dashboard/Settings/Store';
import { getImageUrl } from '../Utils/imageUrl';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        router: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() },
        usePage: () => ({
            props: {
                flash: {},
                auth: { super: true, permissions: {} },
                security: {},
            },
        }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            // Stabil seperti useForm Inertia asli (dipakai di deps effect).
            const setData = React.useCallback((keyOrValues, value) => {
                setDataState((previous) =>
                    typeof keyOrValues === 'object'
                        ? { ...previous, ...keyOrValues }
                        : { ...previous, [keyOrValues]: value },
                );
            }, []);

            return {
                data,
                setData,
                transform: vi.fn(),
                post: vi.fn(),
                put: vi.fn(),
                reset: vi.fn(),
                processing: false,
                isDirty: false,
                errors: {},
            };
        },
    };
});

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Hooks/usePasswordConfirm', () => ({
    usePasswordConfirm: () => ({
        confirmWithPassword: vi.fn(),
        passwordConfirmDialog: null,
    }),
}));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);
// jsdom tidak menyediakan revokeObjectURL (dipakai cleanup preview logo).
URL.revokeObjectURL ??= vi.fn();

describe('POS UI subset fixes', () => {
    it('1: Penyelesaian Retur & Preview Dampak berdampingan full width', () => {
        const { container } = render(
            <SalesReturnForm
                title="Retur Penjualan"
                submitRoute="/sales-returns"
                transaction={{
                    invoice: 'INV-1',
                    created_at: '2026-12-07T00:00:00Z',
                    customer: { name: 'Budi' },
                    payment_method: 'cash',
                    payment_status: 'paid',
                    grand_total: 20000,
                    details: [
                        {
                            id: 1,
                            qty: 2,
                            returned_completed_qty: 0,
                            remaining_returnable_qty: 2,
                            price: 10000,
                            product: { title: 'Ayam Crispy', barcode: '123' },
                        },
                    ],
                }}
            />,
        );

        const penyelesaianCard = screen.getByText('Penyelesaian Retur').parentElement;
        const previewCard = screen.getByText('Preview Dampak').parentElement;
        const wrapper = penyelesaianCard.parentElement;

        // Satu wrapper grid yang sama (berdampingan, responsif),
        // memenuhi lebar bidang konten.
        expect(previewCard.parentElement).toBe(wrapper);
        expect(wrapper).toHaveClass('grid', 'md:grid-cols-2', 'w-full');
        expect(wrapper).not.toHaveClass('xl:w-2/3');
        expect(wrapper).not.toHaveClass('space-y-6');
        // Bukan lagi kolom kanan pada grid form.
        expect(container.querySelector('form')).not.toHaveClass(
            'xl:grid-cols-[1.7fr_1fr]',
        );
    });

    it('2: judul Cari Audit Log hanya satu dan sejajar field lain', () => {
        render(
            <AuditLogsIndex
                auditLogs={{ data: [], last_page: 1, links: [] }}
                filters={{}}
            />,
        );

        expect(screen.getAllByText(/^cari audit log$/i)).toHaveLength(1);
        const search = screen.getByLabelText('Cari Audit Log');
        expect(search).toHaveAttribute(
            'placeholder',
            'Cari target atau deskripsi',
        );
        expect(search).toHaveClass('h-11');
    });

    it('3: input Midtrans/Xendit disabled beneran, aktif tanpa overlay', () => {
        render(
            <Payment
                setting={{ default_gateway: 'cash' }}
                supportedGateways={[{ value: 'cash', label: 'Tunai' }]}
                webhookUrls={{ midtrans: '', xendit: '' }}
            />,
        );

        const cases = [
            ['Midtrans Snap', ['Server Key', 'Client Key']],
            ['Xendit Invoice', ['Secret Key', 'Public Key', 'Callback Token']],
        ];

        for (const [heading, labels] of cases) {
            const card = screen.getByText(heading).parentElement.parentElement;

            for (const label of labels) {
                expect(screen.getByLabelText(label)).toBeDisabled();
            }
            expect(
                card.querySelector('.pointer-events-none, .opacity-50'),
            ).toBeNull();

            fireEvent.click(
                within(card).getByRole("switch", { name: "Nonaktif" })
            );

            for (const label of labels) {
                expect(screen.getByLabelText(label)).toBeEnabled();
                expect(screen.getByLabelText(label)).toHaveAttribute(
                    'autocomplete',
                    'off',
                );
            }
            expect(
                card.querySelector('.pointer-events-none, .opacity-50'),
            ).toBeNull();
        }
    });

    it('4: card Rekening Bank full kiri-kanan', () => {
        render(
            <BankAccounts
                bankAccounts={[
                    {
                        id: 1,
                        bank_name: 'BCA',
                        account_number: '123',
                        account_name: 'Toko',
                        is_active: true,
                        logo_url: null,
                    },
                ]}
            />,
        );

        const wrapper = screen
            .getByText(/daftar rekening/i)
            .closest('.space-y-6');
        expect(wrapper).toHaveClass('w-full');
        expect(wrapper.className).not.toMatch(/max-w-/);
    });

    it('7: preview logo blob:/data: tidak diprefix /storage/', () => {
        const blob = render(
            <Store settings={{ store_logo: 'blob:http://localhost/abc' }} />,
        );
        expect(screen.getByAltText('Logo')).toHaveAttribute(
            'src',
            'blob:http://localhost/abc',
        );
        blob.unmount();

        const data = render(
            <Store settings={{ store_logo: 'data:image/png;base64,AAA' }} />,
        );
        expect(screen.getByAltText('Logo')).toHaveAttribute(
            'src',
            'data:image/png;base64,AAA',
        );
        data.unmount();

        render(<Store settings={{ store_logo: 'store/logo.png' }} />);
        expect(screen.getByAltText('Logo')).toHaveAttribute(
            'src',
            '/storage/store/logo.png',
        );

        expect(getImageUrl('blob:http://localhost/abc')).toBe(
            'blob:http://localhost/abc',
        );
        expect(getImageUrl('data:image/png;base64,AAA')).toBe(
            'data:image/png;base64,AAA',
        );
        expect(getImageUrl('foto.jpg')).toBe('/storage/products/foto.jpg');
    });
});
