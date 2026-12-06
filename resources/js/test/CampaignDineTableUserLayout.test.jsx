// @vitest-environment jsdom
import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import CampaignShow from '../Pages/Dashboard/CrmCampaigns/Show';
import TableFilters from '../Components/DineIn/TableFilters';
import UserCreate from '../Pages/Dashboard/Users/Create';
import UserEdit from '../Pages/Dashboard/Users/Edit';

const pageProps = vi.hoisted(() => ({ current: {} }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, href, ...props }) => (
            <a href={href} {...props}>
                {children}
            </a>
        ),
        router: { post: vi.fn(), get: vi.fn(), delete: vi.fn() },
        usePage: () => ({ props: pageProps.current }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (key, value) =>
                setDataState((previous) => ({ ...previous, [key]: value }));

            return {
                data,
                setData,
                post: vi.fn(),
                transform: vi.fn(),
                processing: false,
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

const roles = [{ name: 'admin' }, { name: 'cashier' }];
const outlets = [
    { id: 1, name: 'Outlet Pusat', code: 'PST' },
    { id: 2, name: 'Outlet Cabang', code: 'CBN' },
];

function expectUserLayout(container) {
    const accountTitle = screen.getByRole('heading', { name: 'Informasi Akun' });
    const outletTitle = screen.getByRole('heading', { name: 'Outlet yang Diizinkan' });
    const accountCard = accountTitle.parentElement;
    const outletCard = outletTitle.closest('section');

    // Both cards sit side by side in one responsive grid, account first.
    expect(accountCard.parentElement).toBe(outletCard.parentElement);
    expect(accountCard.parentElement.className).toContain('xl:grid-cols-2');
    expect(
        accountCard.compareDocumentPosition(outletCard) &
            Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();

    // Titles are headings inside their cards, not fieldset legends that
    // can render outside the card padding.
    expect(container.querySelector('legend')).not.toBeInTheDocument();
    expect(outletTitle.className).toContain('break-words');

    // Akses Group stays full width below the two-column grid.
    const aksesCard = screen.getByText('Akses Group').closest('section');
    expect(aksesCard.className).toContain('w-full');
    expect(aksesCard.parentElement).not.toBe(accountCard.parentElement);
}

describe('CRM campaign show layout', () => {
    it('places Audience Snapshot left of Template Pesan and shows the cancel icon', () => {
        render(
            <CampaignShow
                campaign={{
                    id: 7,
                    name: 'Promo Member',
                    type: 'whatsapp',
                    status: 'draft',
                    processed_at: null,
                    logs: [],
                    audience_snapshot: { total: 12 },
                    message_template: 'Halo {name}',
                }}
            />,
        );

        const audienceCard = screen
            .getByRole('heading', { name: 'Audience Snapshot' })
            .closest('div');
        const templateCard = screen
            .getByRole('heading', { name: 'Template Pesan' })
            .closest('div');

        expect(audienceCard.parentElement).toBe(templateCard.parentElement);
        expect(audienceCard.parentElement.className).toContain('lg:grid-cols-2');
        expect(
            audienceCard.compareDocumentPosition(templateCard) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(screen.getByText('Halo {name}')).toBeInTheDocument();
        expect(screen.getByText(/Delivery Logs/)).toBeInTheDocument();

        const cancelButton = screen.getByRole('button', { name: /Batalkan/ });
        expect(cancelButton.querySelector('svg.tabler-icon-ban')).not.toBeNull();
    });
});

describe('Dine table filters card', () => {
    it('groups filters in a card without changing handler values', () => {
        const onFilterArea = vi.fn();
        const onFilterStatus = vi.fn();
        const onOccupancy = vi.fn();

        render(
            <TableFilters
                areas={[
                    { id: 1, name: 'Indoor' },
                    { id: 2, name: 'Outdoor' },
                ]}
                filterArea=""
                filterStatus="all"
                filters={{ occupancy: 'all' }}
                onFilterArea={onFilterArea}
                onFilterStatus={onFilterStatus}
                onOccupancy={onOccupancy}
            />,
        );

        const card = screen.getByLabelText('Filter meja');
        expect(card.tagName).toBe('SECTION');
        expect(card.className).toContain('rounded-2xl');
        expect(card.className).toContain('border');
        expect(within(card).getByText('Filter Meja')).toBeInTheDocument();
        expect(within(card).getByText('Area')).toBeInTheDocument();
        expect(within(card).getByText('Status')).toBeInTheDocument();
        expect(within(card).getByText('Okupansi')).toBeInTheDocument();

        fireEvent.click(
            within(screen.getByRole('group', { name: 'Filter area meja' })).getByRole(
                'button',
                { name: 'Outdoor' },
            ),
        );
        fireEvent.click(
            within(screen.getByRole('group', { name: 'Filter status meja' })).getByRole(
                'button',
                { name: 'Aktif' },
            ),
        );
        fireEvent.click(
            within(screen.getByRole('group', { name: 'Filter okupansi meja' })).getByRole(
                'button',
                { name: 'Terisi' },
            ),
        );

        expect(onFilterArea).toHaveBeenCalledWith(2);
        expect(onFilterStatus).toHaveBeenCalledWith('active');
        expect(onOccupancy).toHaveBeenCalledWith('occupied');
    });
});

describe('User form layout', () => {
    it('renders create with account and outlet cards side by side', () => {
        pageProps.current = { roles, outlets };
        const { container } = render(<UserCreate />);

        expectUserLayout(container);
        expect(screen.getByText(/Outlet Pusat/)).toBeInTheDocument();
    });

    it('renders edit with the same layout and existing values', () => {
        pageProps.current = {
            roles,
            outlets,
            user: {
                id: 3,
                name: 'Budi Santoso',
                email: 'budi@example.com',
                avatar: null,
                roles: [{ name: 'admin' }],
                outlets: [{ id: 1, pivot: { is_default: true } }],
            },
        };
        const { container } = render(<UserEdit />);

        expectUserLayout(container);
        expect(screen.getByDisplayValue('Budi Santoso')).toBeInTheDocument();
        expect(screen.getByLabelText(/Outlet Pusat/)).toBeChecked();
    });
});
