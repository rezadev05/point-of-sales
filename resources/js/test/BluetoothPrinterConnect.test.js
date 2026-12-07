import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    connectBluetoothPrinter,
    detectBluetoothPrinterConnection,
    disconnectBluetoothPrinter,
    isBluetoothPrinterConnected,
    onBluetoothPrinterDisconnect,
    printViaBluetooth,
} from '../Utils/bluetoothPrinter';

function serialPortStub() {
    const writer = { write: vi.fn(async () => {}), releaseLock: vi.fn() };
    return {
        readable: {},
        writable: { getWriter: () => writer },
        open: vi.fn(async () => {}),
        close: vi.fn(async () => {}),
        _writer: writer,
    };
}

function bleDeviceStub() {
    const characteristic = {
        properties: { write: true },
        writeValueWithResponse: vi.fn(async () => {}),
    };
    const service = {
        getCharacteristics: vi.fn(async () => [characteristic]),
    };
    const device = Object.assign(new EventTarget(), {
        name: 'GOOJPRT',
        gatt: {
            connected: true,
            connect: vi.fn(async () => ({
                getPrimaryService: vi.fn(async () => service),
            })),
            disconnect: vi.fn(() => {
                device.gatt.connected = false;
            }),
        },
    });
    return { device, characteristic };
}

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

describe('detectBluetoothPrinterConnection', () => {
    afterEach(async () => {
        await disconnectBluetoothPrinter();
        vi.unstubAllGlobals();
    });

    it('true bila port serial yang sudah diizinkan bisa dibuka tanpa chooser', async () => {
        const port = serialPortStub();
        const requestPort = vi.fn(async () => { throw new Error('chooser tidak boleh muncul'); });
        vi.stubGlobal('navigator', {
            serial: { getPorts: vi.fn(async () => [port]), requestPort },
        });

        await expect(detectBluetoothPrinterConnection()).resolves.toBe(true);
        expect(port.open).not.toHaveBeenCalled(); // sudah terbuka (readable/writable ada)
        // Print berikutnya memakai port yang sama tanpa chooser.
        await expect(printViaBluetooth(new Uint8Array([1]))).resolves.toEqual(
            expect.objectContaining({ transport: 'serial' }),
        );
        expect(requestPort).not.toHaveBeenCalled();
        expect(port._writer.write).toHaveBeenCalledWith(new Uint8Array([1]));
    });

    it('false bila tidak ada port yang diizinkan dan tidak ada BLE', async () => {
        const requestPort = vi.fn(async () => { throw new Error('chooser tidak boleh muncul'); });
        const requestDevice = vi.fn(async () => { throw new Error('chooser tidak boleh muncul'); });
        vi.stubGlobal('navigator', {
            serial: { getPorts: vi.fn(async () => []), requestPort },
            bluetooth: { getDevices: vi.fn(async () => []), requestDevice },
        });

        await expect(detectBluetoothPrinterConnection()).resolves.toBe(false);
        expect(requestPort).not.toHaveBeenCalled();
        expect(requestDevice).not.toHaveBeenCalled();
    });

    it('false bila port yang diizinkan tidak bisa dibuka (printer mati)', async () => {
        const port = {
            open: vi.fn(async () => { throw new Error('No such device'); }),
            close: vi.fn(async () => {}),
        };
        vi.stubGlobal('navigator', {
            serial: { getPorts: vi.fn(async () => [port]) },
        });

        await expect(detectBluetoothPrinterConnection()).resolves.toBe(false);
    });

    it('true lewat BLE bila serial tidak tersedia tapi perangkat BLE yang diizinkan bisa tersambung', async () => {
        const { device } = bleDeviceStub();
        vi.stubGlobal('navigator', {
            bluetooth: { getDevices: vi.fn(async () => [device]) },
        });

        await expect(detectBluetoothPrinterConnection()).resolves.toBe(true);
    });

    it('tidak pernah melempar: getPorts yang gagal dianggap tidak ada perangkat', async () => {
        vi.stubGlobal('navigator', {
            serial: { getPorts: vi.fn(async () => { throw new Error('ditolak'); }) },
            bluetooth: { getDevices: vi.fn(async () => []) },
        });

        await expect(detectBluetoothPrinterConnection()).resolves.toBe(false);
    });
});

describe('isBluetoothPrinterConnected', () => {
    afterEach(async () => {
        await disconnectBluetoothPrinter();
        vi.unstubAllGlobals();
    });

    it('false bila tidak ada koneksi di sesi ini', () => {
        expect(isBluetoothPrinterConnected()).toBe(false);
    });

    it('true setelah terhubung lewat Web Serial SPP, false lagi setelah disconnect', async () => {
        const port = serialPortStub();
        vi.stubGlobal('navigator', {
            serial: {
                getPorts: vi.fn(async () => []),
                requestPort: vi.fn(async () => port),
            },
        });

        await connectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(true);

        await disconnectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(false);
    });

    it('true setelah terhubung lewat BLE, false lagi setelah disconnect', async () => {
        const { device } = bleDeviceStub();
        vi.stubGlobal('navigator', {
            bluetooth: { getDevices: vi.fn(async () => [device]) },
        });

        await connectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(true);

        await disconnectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(false);
    });

    it('tidak pernah membuka koneksi sendiri (tidak ada chooser, tidak ada getPorts/getDevices)', () => {
        const getPorts = vi.fn(async () => { throw new Error('tidak boleh dipanggil'); });
        const getDevices = vi.fn(async () => { throw new Error('tidak boleh dipanggil'); });
        vi.stubGlobal('navigator', {
            serial: { getPorts, requestPort: vi.fn() },
            bluetooth: { getDevices },
        });

        expect(isBluetoothPrinterConnected()).toBe(false);
        expect(getPorts).not.toHaveBeenCalled();
        expect(getDevices).not.toHaveBeenCalled();
    });
});

describe('onBluetoothPrinterDisconnect', () => {
    afterEach(async () => {
        await disconnectBluetoothPrinter();
        vi.unstubAllGlobals();
    });

    it('memberi tahu saat port serial terputus (perangkat dicabut)', async () => {
        const serial = Object.assign(new EventTarget(), {
            getPorts: vi.fn(async () => []),
            requestPort: vi.fn(async () => serialPortStub()),
        });
        vi.stubGlobal('navigator', { serial });

        await connectBluetoothPrinter();
        const listener = vi.fn();
        const stop = onBluetoothPrinterDisconnect(listener);
        serial.dispatchEvent(new Event('disconnect'));

        expect(listener).toHaveBeenCalledTimes(1);
        stop();
    });

    it('memberi tahu saat link BLE putus (gattserverdisconnected)', async () => {
        const { device } = bleDeviceStub();
        vi.stubGlobal('navigator', {
            bluetooth: { getDevices: vi.fn(async () => [device]) },
        });

        await connectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(true);
        const listener = vi.fn();
        const stop = onBluetoothPrinterDisconnect(listener);
        device.dispatchEvent(new Event('gattserverdisconnected'));

        expect(listener).toHaveBeenCalledTimes(1);
        stop();
    });

    it('tidak memberi tahu untuk perangkat BLE lain yang gagal saat connect', async () => {
        const { device: goodDevice } = bleDeviceStub();
        // Perangkat ini tersambung GATT tapi tidak punya layanan tulis:
        // listener-nya terpasang saat connect, lalu gagal dan dilepas.
        const badDevice = Object.assign(new EventTarget(), {
            name: 'Lain',
            gatt: {
                connected: true,
                connect: vi.fn(async () => ({
                    getPrimaryService: vi.fn(async () => { throw new Error('no service'); }),
                })),
                disconnect: vi.fn(() => { badDevice.gatt.connected = false; }),
            },
        });
        vi.stubGlobal('navigator', {
            bluetooth: { getDevices: vi.fn(async () => [badDevice, goodDevice]) },
        });

        await connectBluetoothPrinter();
        expect(isBluetoothPrinterConnected()).toBe(true);
        const listener = vi.fn();
        const stop = onBluetoothPrinterDisconnect(listener);
        badDevice.dispatchEvent(new Event('gattserverdisconnected'));

        expect(listener).not.toHaveBeenCalled();
        stop();
    });
});
