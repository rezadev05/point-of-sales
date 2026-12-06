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
        // mouse pengguna di halaman Payment — bukan pada input sr-only.
        const pill = container.querySelector('span[aria-hidden="true"]');
        expect(pill).not.toBeNull();
        fireEvent.click(pill);

        // Nilai checked harus dibaca sinkron di handler: React mengembalikan
        // DOM input terkontrol ke nilai prop setelah event, jadi membaca
        // e.target.checked belakangan memberi nilai lama.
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
    // Urutan switch di halaman: bank, QRIS, Midtrans, Midtrans produksi,
    // Xendit, Xendit produksi.
    return screen.getAllByRole('switch');
}

function pillOf(switchEl) {
    // Klik pada pill visual (bukan input sr-only): jalur inilah yang
    // nge-glitch sebelum perbaikan (label htmlFor + bersarang).
    return switchEl.closest('label').querySelector('span[aria-hidden="true"]');
}

describe('Payment gateway toggle on/off', () => {
    it('toggles Midtrans exactly once per click and flips its inputs with it', () => {
        renderPayment();
        const switches = gatewaySwitches();
        const midtransSwitch = switches[2];

        expect(midtransSwitch).not.toBeChecked();
        expect(screen.getByLabelText('Server Key')).toBeDisabled();
        expect(screen.getByLabelText('Client Key')).toBeDisabled();

        // Klik pill Midtrans sekali: aktif, input ikut aktif.
        fireEvent.click(pillOf(midtransSwitch));
        expect(screen.getAllByRole('switch')[2]).toBeChecked();
        expect(screen.getByLabelText('Server Key')).not.toBeDisabled();
        expect(screen.getByLabelText('Client Key')).not.toBeDisabled();

        // Klik lagi: kembali nonaktif, input ikut nonaktif (tidak nyangkut).
        fireEvent.click(pillOf(screen.getAllByRole('switch')[2]));
        expect(screen.getAllByRole('switch')[2]).not.toBeChecked();
        expect(screen.getByLabelText('Server Key')).toBeDisabled();
        expect(screen.getByLabelText('Client Key')).toBeDisabled();
    });

    it('toggles Xendit exactly once per click, repeatedly', () => {
        renderPayment();
        const xenditSwitch = () => screen.getAllByRole('switch')[4];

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

        // Satu slot hint Midtrans + dua slot hint Xendit: tinggi card tidak
        // berubah saat hint muncul/hilang, switch Mode Produksi tidak bergeser.
        expect(container.querySelectorAll('div.min-h-5').length).toBe(3);
    });
});
