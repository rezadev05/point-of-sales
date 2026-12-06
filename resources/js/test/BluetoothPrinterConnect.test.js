import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    connectBluetoothPrinter,
    disconnectBluetoothPrinter,
} from '../Utils/bluetoothPrinter';

describe('connectBluetoothPrinter', () => {
    afterEach(async () => {
        await disconnectBluetoothPrinter();
        vi.unstubAllGlobals();
    });

    it('menghubungkan lewat Web Serial SPP', async () => {
        const port = {
            readable: {},
            writable: {},
            open: vi.fn(async () => {}),
            close: vi.fn(async () => {}),
        };
        vi.stubGlobal('navigator', {
            serial: {
                getPorts: vi.fn(async () => []),
                requestPort: vi.fn(async () => port),
            },
        });

        await expect(connectBluetoothPrinter()).resolves.toEqual({
            transport: 'serial',
            deviceName: 'Printer Bluetooth (Serial)',
        });
    });

    it('pembatalan pemilih perangkat menjadi pesan Indonesia', async () => {
        const cancelled = new Error('No port selected by the user.');
        cancelled.name = 'NotFoundError';
        vi.stubGlobal('navigator', {
            serial: {
                getPorts: vi.fn(async () => []),
                requestPort: vi.fn(async () => { throw cancelled; }),
            },
        });

        await expect(connectBluetoothPrinter()).rejects.toThrow(/Perangkat belum dipilih/);
        await expect(connectBluetoothPrinter()).rejects.not.toThrow(/No port selected/);
    });
});
