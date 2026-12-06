// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Form from '../Pages/Dashboard/CustomerVouchers/Form';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = (keyOrUpdater, value) => {
                setDataState((previous) =>
                    typeof keyOrUpdater === 'function'
                        ? keyOrUpdater(previous)
                        : { ...previous, [keyOrUpdater]: value },
                );
            };

            return {
                data,
                setData,
                post: () => {},
                put: () => {},
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name) => `/${name}`;

describe('Customer voucher form', () => {
    it('renders the create form and switches member scope', () => {
        render(
            <Form
                mode="create"
                customers={[
                    {
                        id: 1,
                        name: 'Andi Nugraha',
                        no_telp: '081234567801',
                        is_loyalty_member: true,
                        loyalty_tier: 'gold',
                        loyalty_points: 324,
                    },
                ]}
            />,
        );

        expect(screen.getByText('Buat Voucher Customer')).toBeInTheDocument();
        expect(screen.getByLabelText(/terkunci satu member/i)).toBeChecked();
        expect(screen.getByText('Pelanggan')).toBeInTheDocument();

        fireEvent.click(screen.getByLabelText(/bisa digunakan member siapapun/i));

        expect(screen.getByLabelText(/bisa digunakan member siapapun/i)).toBeChecked();
        expect(screen.queryByText('Pelanggan')).not.toBeInTheDocument();
        expect(
            screen.getByText(/sekali pakai untuk yang pertama menggunakannya/i),
        ).toBeInTheDocument();
    });
});
