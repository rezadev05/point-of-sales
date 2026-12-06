// @vitest-environment jsdom
import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PosCashPayment from '../Components/POS/PosCashPayment';
import PosClock, { formatPosClock } from '../Components/POS/PosClock';
import NumpadModal from '../Components/POS/NumpadModal';

describe('PosCashPayment nominal cepat', () => {
    it('shows only admin nominals, never the payable total automatically', () => {
        const setCashInput = vi.fn();
        render(
            <PosCashPayment
                isCashPayment
                payable={55000}
                cash={0}
                cashInput=""
                setCashInput={setCashInput}
                quickCashNominals={[20000, 50000, 100000]}
            />
        );

        expect(screen.getByRole('button', { name: /20\.000/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /50\.000/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /100\.000/ })).toBeInTheDocument();
        // Total 55.000 dan turunan pembulatannya (60.000) tidak muncul
        // sebagai nominal cepat kecuali admin mengaturnya.
        expect(screen.queryByRole('button', { name: /55\.000/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /60\.000/ })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: /100\.000/ }));
        expect(setCashInput).toHaveBeenCalledWith('100000');
    });

    it('fills the exact payable only via the Uang Pas button', () => {
        const setCashInput = vi.fn();
        render(
            <PosCashPayment
                isCashPayment
                payable={55000}
                cash={0}
                cashInput=""
                setCashInput={setCashInput}
                quickCashNominals={[]}
            />
        );

        expect(screen.queryByText('Nominal Cepat')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Uang Pas' }));
        expect(setCashInput).toHaveBeenCalledTimes(1);
        expect(setCashInput).toHaveBeenCalledWith('55000');
    });

    it('has no hardcoded quick amounts in the numpad', () => {
        render(
            <NumpadModal
                isOpen
                onClose={() => {}}
                onConfirm={() => {}}
                title="Jumlah Bayar"
                initialValue={0}
                isCurrency
            />
        );

        expect(screen.queryByRole('button', { name: /\+10rb/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /\+20rb/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /\+50rb/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /\+100rb/ })).toBeNull();
    });
});

describe('PosClock', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
    });

    it('formats date and time with seconds in the app timezone', () => {
        const instant = new Date('2026-12-06T11:01:20Z');

        const jakarta = formatPosClock(instant, 'Asia/Jakarta');
        expect(jakarta.timeLabel).toMatch(/18[.:]01[.:]20/);
        expect(jakarta.dateLabel).toContain('6 Desember 2026');

        expect(formatPosClock(instant, 'Asia/Makassar').timeLabel).toMatch(
            /19[.:]01[.:]20/
        );
        expect(formatPosClock(instant, 'Asia/Jayapura').timeLabel).toMatch(
            /20[.:]01[.:]20/
        );
    });

    it('falls back to Asia/Jakarta for missing or invalid timezone', () => {
        const instant = new Date('2026-12-06T11:01:20Z');

        expect(formatPosClock(instant, undefined).timeLabel).toMatch(
            /18[.:]01[.:]20/
        );
        expect(formatPosClock(instant, 'Zona/TidakAda').timeZone).toBe(
            'Asia/Jakarta'
        );
    });

    it('ticks every second and cleans up its interval', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-06T11:01:20Z'));
        const clearIntervalSpy = vi.spyOn(globalThis, 'clearInterval');

        const { unmount } = render(<PosClock timeZone="Asia/Jakarta" />);
        expect(screen.getByText(/18[.:]01[.:]20/)).toBeInTheDocument();
        expect(screen.getByText(/6 Desember 2026/)).toBeInTheDocument();

        act(() => {
            vi.advanceTimersByTime(1000);
        });
        expect(screen.getByText(/18[.:]01[.:]21/)).toBeInTheDocument();

        unmount();
        expect(clearIntervalSpy).toHaveBeenCalled();
    });
});
