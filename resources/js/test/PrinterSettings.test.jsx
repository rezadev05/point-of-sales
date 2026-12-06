// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Printer from '../Pages/Dashboard/Settings/Printer';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        Head: () => null,
        usePage: () => ({ props: { receiptSettings: { store: {} } } }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            return {
                data,
                setData: (key, value) => setDataState((prev) => ({ ...prev, [key]: value })),
                post: () => {},
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Components/Receipt/ThermalReceipt', () => ({
    default: () => <div>Struk 80</div>,
    ThermalReceipt58mm: () => <div>Struk 58</div>,
}));

vi.mock('@/Utils/authorization', () => ({
    useAuthorization: () => ({ can: () => true }),
}));

vi.mock('@/Utils/escpos', () => ({
    requestPrinter: vi.fn(),
    disconnectPrinter: vi.fn(),
    printReceipt: vi.fn(),
    kickDrawer: vi.fn(),
}));

globalThis.route = (name) => `/${name}`;

describe('Pengaturan Printer', () => {
    it('card full width, toggle grid, tombol sejajar, preview di bawah', () => {
        const { container } = render(
            <Printer
                settings={{
                    printer_auto_print: false,
                    printer_paper_size: '58mm',
                    receipt_footer_text: '',
                }}
            />,
        );

        const form = container.querySelector('form');
        expect(form.className).toContain('w-full');
        expect(form.className).not.toContain('max-w-lg');

        const toggle = screen.getByLabelText('Tampilkan logo toko');
        expect(toggle.closest('label').parentElement.className).toContain('sm:grid-cols-2');

        const connect = screen.getByRole('button', { name: 'Hubungkan Printer' });
        const save = screen.getByRole('button', { name: 'Simpan Pengaturan' });
        expect(connect.parentElement).toBe(save.parentElement);
        expect(connect.parentElement.className).toContain('flex-wrap');
        expect(connect.className).toContain('h-10');
        expect(save.className).toContain('h-10');

        const preview = screen.getByText('Preview 80mm');
        expect(
            form.compareDocumentPosition(preview) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(screen.getByText('Preview 58mm')).toBeInTheDocument();
    });
});
