// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import Switch from '../Components/UI/Switch';

describe('Switch toggle glitch', () => {
    it('fires onChange exactly once when the visible pill is clicked', () => {
        const seen = [];
        const onChange = vi.fn((e) => seen.push(e.target.checked));
        const { container } = render(
            <Switch checked={false} onChange={onChange} label="Nonaktif" />,
        );

        // Klik tepat pada pill visual (span aria-hidden), seperti klik
        // mouse pengguna di halaman Payment.
        const pill = container.querySelector('span[aria-hidden="true"]');
        expect(pill).not.toBeNull();
        fireEvent.click(pill);

        expect(onChange).toHaveBeenCalledTimes(1);
        expect(seen).toEqual([true]);
    });

    it('fires onChange exactly once when the status text is clicked', () => {
        const seen = [];
        const onChange = vi.fn((e) => seen.push(e.target.checked));
        render(<Switch checked={false} onChange={onChange} label="Nonaktif" />);

        fireEvent.click(screen.getByText('Nonaktif'));

        expect(onChange).toHaveBeenCalledTimes(1);
        expect(seen).toEqual([true]);
    });

    it('keeps track colour and knob position driven by the same checked prop', () => {
        const { container, rerender } = render(
            <Switch checked={false} onChange={vi.fn()} label="Nonaktif" />,
        );
        const pill = () => container.querySelector('span[aria-hidden="true"]');
        const knob = () => pill().firstChild;

        // Nonaktif: track abu-abu, knob kiri.
        expect(pill().className).not.toContain('bg-primary-600');
        expect(knob().className).toContain('translate-x-1');
        expect(knob().className).not.toContain('translate-x-6');

        // Aktif: track dan knob harus berubah bersamaan dari prop yang sama,
        // bukan dari state DOM :checked (peer-checked) yang bisa tertinggal.
        rerender(<Switch checked onChange={vi.fn()} label="Aktif" />);
        expect(pill().className).toContain('bg-primary-600');
        expect(knob().className).toContain('translate-x-6');
        expect(knob().className).not.toContain('translate-x-1');
    });

    it('does not call onChange when disabled', () => {
        const onChange = vi.fn();
        const { container } = render(
            <Switch checked={false} onChange={onChange} label="Nonaktif" disabled />,
        );

        fireEvent.click(container.querySelector('span[aria-hidden="true"]'));
        expect(onChange).not.toHaveBeenCalled();
    });
});

// ---- Level halaman Payment: toggle Midtrans/Xendit on/off berulang ----
import Payment from '../Pages/Dashboard/Settings/Payment';

const paymentMocks = vi.hoisted(() => ({
    put: vi.fn(),
    flash: {},
    errors: {},
}));

vi.mock('@inertiajs/react', async () => {
    const ReactLib = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        usePage: () => ({
            props: {
                flash: paymentMocks.flash,
                auth: { super: true, permissions: {} },
            },
        }),
        useForm: (initial) => {
            const [data, setDataState] = ReactLib.useState(initial);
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
                transform: () => {},
                put: paymentMocks.put,
                processing: false,
                errors: paymentMocks.errors,
                clearErrors: () => {},
            };
        },
    };
});

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

globalThis.route = (name) => `/${name}`;

function renderPayment() {
    return render(
        <Payment
            setting={{ default_gateway: 'cash' }}
            supportedGateways={[
                { value: 'cash', label: 'Tunai' },
                { value: 'midtrans', label: 'Midtrans' },
                { value: 'xendit', label: 'Xendit' },
            ]}
            webhookUrls={{ midtrans: 'https://example.test/midtrans', xendit: 'https://example.test/xendit' }}
        />,
    );
}

function gatewaySwitches() {
    // Urutan switch di halaman: bank, QRIS, Midtrans produksi, Midtrans,
    // Xendit produksi, Xendit. Mode Produksi ada di header tiap card, di
    // sebelah kiri toggle Aktif/Nonaktif, jadi muncul sebelum toggle enable.
    return screen.getAllByRole('switch');
}

function pillOf(switchEl) {
    // Switch berbasis button: pill visual ada di dalam button itu sendiri.
    return switchEl.querySelector('span[aria-hidden="true"]');
}

describe('Payment gateway toggle on/off', () => {
    it('toggles Midtrans exactly once per click and flips its inputs with it', () => {
        renderPayment();
        const switches = gatewaySwitches();
        const midtransSwitch = switches[3];

        expect(midtransSwitch).not.toBeChecked();
        expect(screen.getByLabelText('Server Key')).toBeDisabled();
        expect(screen.getByLabelText('Client Key')).toBeDisabled();

        // Klik pill Midtrans sekali: aktif, input ikut aktif.
        fireEvent.click(pillOf(midtransSwitch));
        expect(screen.getAllByRole('switch')[3]).toBeChecked();
        expect(screen.getByLabelText('Server Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Client Key')).not.toBeDisabled();

        // Klik lagi: kembali nonaktif, input ikut nonaktif (tidak nyangkut).
        fireEvent.click(pillOf(screen.getAllByRole('switch')[3]));
        expect(screen.getAllByRole('switch')[3]).not.toBeChecked();
        expect(screen.getByLabelText('Server Key')).toBeDisabled();
        expect(screen.getByLabelText('Client Key')).toBeDisabled();
    });

    it('toggles Xendit exactly once per click, repeatedly', () => {
        renderPayment();
        const xenditSwitch = () => screen.getAllByRole('switch')[5];

        expect(xenditSwitch()).not.toBeChecked();
        expect(screen.getByLabelText('Secret Key')).toBeDisabled();

        for (let i = 0; i < 3; i++) {
            fireEvent.click(pillOf(xenditSwitch()));
            expect(xenditSwitch()).toBeChecked();
            expect(screen.getByLabelText('Secret Key')).not.toBeDisabled();
            expect(screen.getByLabelText('Callback Token')).not.toBeDisabled();

            fireEvent.click(pillOf(xenditSwitch()));
            expect(xenditSwitch()).not.toBeChecked();
            expect(screen.getByLabelText('Secret Key')).toBeDisabled();
            expect(screen.getByLabelText('Callback Token')).toBeDisabled();
        }
    });

    it('keeps the Midtrans/Xendit status label at a fixed width so the pill does not jump', () => {
        const { container } = renderPayment();

        // Label status "Aktif"/"Nonaktif" Midtrans & Xendit berlebar tetap.
        const fixedLabels = container.querySelectorAll('span.inline-block.w-16.text-right');
        expect(fixedLabels.length).toBe(2);
    });

    it('reserves fixed-height slots for the Midtrans/Xendit secret hints', () => {
        const { container } = renderPayment();

        // Satu slot hint Midtrans + dua slot hint Xendit, masing-masing
        // setinggi satu baris: tinggi card tidak berubah saat hint
        // muncul/hilang.
        expect(container.querySelectorAll('div.min-h-4').length).toBe(3);
    });

    it('places Midtrans and Xendit side by side with Mode Produksi in the header, left of the enable toggle', () => {
        const { container } = renderPayment();

        // Kedua card dibungkus satu grid 2 kolom di layar lebar.
        const grid = container.querySelector('div.grid.gap-6.xl\\:grid-cols-2');
        expect(grid).not.toBeNull();
        expect(grid.children.length).toBe(2);

        // Urutan switch: produksi Midtrans sebelum enable Midtrans,
        // produksi Xendit sebelum enable Xendit.
        const switches = screen.getAllByRole('switch');
        expect(switches[2]).toHaveAccessibleName('Mode Produksi');
        expect(switches[3]).toHaveAccessibleName('Nonaktif');
        expect(switches[4]).toHaveAccessibleName('Mode Produksi');
        expect(switches[5]).toHaveAccessibleName('Nonaktif');

        // Mode Produksi nonaktif (disabled) selama gateway-nya nonaktif.
        expect(switches[2]).toBeDisabled();
        expect(switches[4]).toBeDisabled();
    });

    it('toggles Mode Produksi from the header once the gateway is enabled', () => {
        renderPayment();
        const switches = () => screen.getAllByRole('switch');

        // Aktifkan Midtrans dulu lewat toggle enable-nya.
        fireEvent.click(pillOf(switches()[3]));
        expect(switches()[3]).toBeChecked();

        // Mode Produksi kini aktif diklik dan membalik state-nya.
        expect(switches()[2]).not.toBeDisabled();
        fireEvent.click(pillOf(switches()[2]));
        expect(switches()[2]).toBeChecked();
    });
});
