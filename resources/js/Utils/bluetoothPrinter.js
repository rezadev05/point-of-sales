/**
 * Bluetooth transport for ESC/POS receipts (Phase 7).
 *
 * Fallback order, matching what browsers can actually reach:
 *  1. Web Serial SPP/RFCOMM — primary path. Bluetooth Classic serial
 *     printers (the usual mode of 58mm units such as GOOJPRT) appear
 *     as serial ports after OS pairing; Chrome/Edge on Windows and
 *     newer Chrome on Android can open them. Needs a secure context
 *     (HTTPS or localhost) and a user-picked device.
 *  2. Web Bluetooth BLE (GATT) — fallback for units that also expose
 *     a BLE service. The exact GOOJPRT model is unknown, so no single
 *     UUID is assumed: common thermal-printer services are offered to
 *     the chooser and the first writable characteristic found is used.
 *  3. The existing print page (window.print) stays available in the
 *     UI as the last fallback; this module never triggers it itself,
 *     so cancelling a device chooser does not pop a print dialog.
 *
 * Granted ports/devices are remembered for the page session and
 * reused when the user connects or prints, before showing a chooser
 * again. `detectBluetoothPrinterConnection()` is the one probe that
 * opens a connection without a user gesture: the Printer settings
 * page calls it on load (and once after an unexpected drop) to
 * reconnect to an already-granted printer. It never shows a
 * chooser, and the page only calls it while the user has not
 * pressed Disconnect in the current page session. Pairing/picking
 * a new device still starts from an explicit user action (Connect
 * button or print).
 */

// SPP service class UUID, used to filter the serial chooser to
// Bluetooth serial devices when the browser supports that filter.
const SPP_SERVICE_CLASS_ID = "00001101-0000-1000-8000-00805f9b34fb";

// BLE services commonly exposed by 58mm thermal printers / serial
// modules. Discovery list only — none is claimed for a specific unit.
export const PRINTER_BLE_SERVICES = [
    "000018f0-0000-1000-8000-00805f9b34fb", // common printer service
    "0000ff00-0000-1000-8000-00805f9b34fb",
    "0000ffe0-0000-1000-8000-00805f9b34fb", // HM-10 style serial
    "49535343-fe7d-4ae5-8fa9-9fafd205e455", // ISSC transparent UART
    "6e400001-b5a3-f393-e0a9-e50e24dcca9e", // Nordic UART
    "e7810a71-73ae-499d-8c15-faa9aef0c3f2",
    "0000aabb-0000-1000-8000-00805f9b34fb",
    "0000abf0-0000-1000-8000-00805f9b34fb",
];

const BLE_CHUNK_BYTES = 20; // safe default MTU payload for cheap modules

let cachedSerialPort = null;
let cachedBleDevice = null;
let cachedBleCharacteristic = null;

// Subscribers notified when the printer drops mid-session (device
// unplugged / BLE link lost). The Printer settings page uses this to
// flip back to the "not connected" button set.
const disconnectListeners = new Set();
let serialDisconnectListener = null;
let serialDisconnectTarget = null;
const bleDisconnectWired = new WeakSet();

function notifyDisconnectListeners() {
    for (const listener of [...disconnectListeners]) {
        try {
            listener();
        } catch {
            // A failing listener must not break the others.
        }
    }
}

function handleTransportDisconnect() {
    cachedSerialPort = null;
    cachedBleDevice = null;
    cachedBleCharacteristic = null;
    notifyDisconnectListeners();
}

// A BLE device that drops while it is the active printer. Devices that
// failed to connect (e.g. while probing) never became the active
// printer, so their late disconnect event is ignored.
function handleBleDeviceDisconnected(event) {
    const device = event?.target;
    if (device && cachedBleDevice && device !== cachedBleDevice) return;
    handleTransportDisconnect();
}

function ensureSerialDisconnectListener() {
    const serial = typeof navigator !== "undefined" ? navigator.serial : undefined;
    if (!serial?.addEventListener) return;
    // Re-attach when the Serial object itself changed (e.g. tests
    // re-stub navigator); in production it is the same object, so
    // this registers exactly once.
    if (serialDisconnectListener && serialDisconnectTarget === serial) return;
    serialDisconnectListener = (event) => {
        if (!cachedSerialPort) return;
        const target = event?.target;
        if (target && target !== cachedSerialPort && target !== serial) return;
        handleTransportDisconnect();
    };
    serialDisconnectTarget = serial;
    serial.addEventListener("disconnect", serialDisconnectListener);
}

export class BluetoothPrintError extends Error {
    constructor(message, code = "failed") {
        super(message);
        this.name = "BluetoothPrintError";
        this.code = code; // unsupported | insecure | cancelled | failed
    }
}

const isCancelled = (error) =>
    error?.name === "NotFoundError" || error?.name === "AbortError";

function assertSecureContext() {
    if (typeof window !== "undefined" && !window.isSecureContext) {
        throw new BluetoothPrintError(
            "Print Bluetooth butuh koneksi aman (HTTPS). Buka POS lewat HTTPS, atau gunakan tombol Cetak.",
            "insecure",
        );
    }
}

export function bluetoothSupport() {
    const nav = typeof navigator !== "undefined" ? navigator : {};
    return {
        serial: "serial" in nav,
        bluetooth: "bluetooth" in nav,
        secure:
            typeof window === "undefined" ? true : window.isSecureContext,
    };
}

async function openSerialPort(port) {
    if (!port.readable || !port.writable) {
        await port.open({ baudRate: 9600 });
    }
    return port;
}

async function pickSerialPort(onStatus) {
    if (cachedSerialPort) {
        try {
            return await openSerialPort(cachedSerialPort);
        } catch {
            cachedSerialPort = null;
        }
    }

    // Reuse a port the user already granted this origin, if any.
    try {
        const granted = await navigator.serial.getPorts();
        for (const port of granted) {
            try {
                cachedSerialPort = await openSerialPort(port);
                return cachedSerialPort;
            } catch {
                // Granted but unreachable (printer off); try the next.
            }
        }
    } catch {
        // getPorts unsupported; fall through to the chooser.
    }

    onStatus?.("Pilih printer Bluetooth yang sudah dipasangkan…");
    let port;
    try {
        port = await navigator.serial.requestPort({
            filters: [{ bluetoothServiceClassId: SPP_SERVICE_CLASS_ID }],
        });
    } catch (error) {
        if (isCancelled(error)) throw error;
        // Older browsers reject the Bluetooth filter shape; retry plain.
        port = await navigator.serial.requestPort();
    }
    cachedSerialPort = await openSerialPort(port);
    return cachedSerialPort;
}

async function printViaSerial(payload, onStatus) {
    const port = await pickSerialPort(onStatus);
    onStatus?.("Mengirim struk ke printer…");
    const writer = port.writable.getWriter();
    try {
        await writer.write(payload);
    } catch (error) {
        cachedSerialPort = null;
        try {
            await port.close();
        } catch {
            // Already closed; nothing to clean up.
        }
        throw error;
    } finally {
        writer.releaseLock();
    }
    return { transport: "serial", deviceName: "Printer Bluetooth (Serial)" };
}

async function findWritableCharacteristic(server) {
    for (const serviceUuid of PRINTER_BLE_SERVICES) {
        let service;
        try {
            service = await server.getPrimaryService(serviceUuid);
        } catch {
            continue; // Service not exposed by this unit.
        }
        const characteristics = await service.getCharacteristics();
        const writable = characteristics.find(
            (characteristic) =>
                characteristic.properties.write ||
                characteristic.properties.writeWithoutResponse,
        );
        if (writable) return writable;
    }
    return null;
}

async function connectBleDevice(device) {
    const server = await device.gatt.connect();
    if (!bleDisconnectWired.has(device)) {
        bleDisconnectWired.add(device);
        device.addEventListener("gattserverdisconnected", handleBleDeviceDisconnected);
    }
    const characteristic = await findWritableCharacteristic(server);
    if (!characteristic) {
        try {
            device.gatt.disconnect();
        } catch {
            // Ignore; reporting the real problem matters more.
        }
        throw new BluetoothPrintError(
            "Printer terhubung, tapi tidak ditemukan jalur tulis Bluetooth (BLE). Coba pasangkan printer di pengaturan perangkat lalu ulangi, atau gunakan tombol Cetak.",
            "failed",
        );
    }
    cachedBleDevice = device;
    cachedBleCharacteristic = characteristic;
    return characteristic;
}

async function pickBleCharacteristic(onStatus) {
    if (
        cachedBleDevice?.gatt?.connected &&
        cachedBleCharacteristic
    ) {
        return cachedBleCharacteristic;
    }
    if (cachedBleDevice) {
        try {
            return await connectBleDevice(cachedBleDevice);
        } catch {
            cachedBleDevice = null;
            cachedBleCharacteristic = null;
        }
    }

    // Reuse a previously granted device before showing the chooser.
    if (typeof navigator.bluetooth.getDevices === "function") {
        try {
            for (const device of await navigator.bluetooth.getDevices()) {
                try {
                    return await connectBleDevice(device);
                } catch {
                    // Granted but unreachable; try the next one.
                }
            }
        } catch {
            // getDevices unsupported/blocked; use the chooser.
        }
    }

    onStatus?.("Pilih printer Bluetooth (BLE)…");
    const device = await navigator.bluetooth.requestDevice({
        acceptAllDevices: true,
        optionalServices: PRINTER_BLE_SERVICES,
    });
    onStatus?.("Menghubungkan ke printer…");
    return connectBleDevice(device);
}

async function printViaBle(payload, onStatus) {
    const characteristic = await pickBleCharacteristic(onStatus);
    onStatus?.("Mengirim struk ke printer…");

    const writeWithoutResponse =
        characteristic.properties.writeWithoutResponse &&
        typeof characteristic.writeValueWithoutResponse === "function";

    for (let offset = 0; offset < payload.length; offset += BLE_CHUNK_BYTES) {
        const chunk = payload.slice(offset, offset + BLE_CHUNK_BYTES);
        if (writeWithoutResponse) {
            await characteristic.writeValueWithoutResponse(chunk);
            // Cheap BLE modules drop data if flooded; pace the chunks.
            await new Promise((resolve) => setTimeout(resolve, 20));
        } else {
            await characteristic.writeValueWithResponse(chunk);
        }
    }

    return {
        transport: "ble",
        deviceName: cachedBleDevice?.name || "Printer Bluetooth (BLE)",
    };
}

/**
 * Connect (pair/pick + open) a Bluetooth printer without printing,
 * using the same transport order as printViaBluetooth: Web Serial
 * SPP first, Web Bluetooth BLE fallback. Errors are Indonesian.
 */
export async function connectBluetoothPrinter({ onStatus } = {}) {
    assertSecureContext();
    const support = bluetoothSupport();

    if (!support.serial && !support.bluetooth) {
        throw new BluetoothPrintError(
            "Browser ini tidak mendukung print Bluetooth. Gunakan Chrome/Edge di Windows atau Android.",
            "unsupported",
        );
    }

    let serialError = null;
    if (support.serial) {
        try {
            await pickSerialPort(onStatus);
            return { transport: "serial", deviceName: "Printer Bluetooth (Serial)" };
        } catch (error) {
            if (isCancelled(error)) {
                throw new BluetoothPrintError(
                    "Perangkat belum dipilih. Pasangkan printer Bluetooth di pengaturan perangkat, lalu coba lagi.",
                    "cancelled",
                );
            }
            serialError = error;
        }
    }

    if (support.bluetooth) {
        try {
            await pickBleCharacteristic(onStatus);
            return {
                transport: "ble",
                deviceName: cachedBleDevice?.name || "Printer Bluetooth (BLE)",
            };
        } catch (error) {
            if (error instanceof BluetoothPrintError) throw error;
            if (isCancelled(error)) {
                throw new BluetoothPrintError(
                    "Perangkat belum dipilih. Nyalakan printer dan pastikan Bluetooth aktif, lalu coba lagi.",
                    "cancelled",
                );
            }
            throw new BluetoothPrintError(
                "Gagal terhubung ke printer Bluetooth. Pastikan printer menyala, sudah dipasangkan, dan dekat dengan perangkat, lalu coba lagi.",
                "failed",
            );
        }
    }

    throw new BluetoothPrintError(
        serialError
            ? "Gagal terhubung ke printer Bluetooth. Pastikan printer menyala dan sudah dipasangkan di Windows/Android, lalu coba lagi."
            : "Browser ini tidak mendukung print Bluetooth. Gunakan Chrome/Edge di Windows atau Android.",
        serialError ? "failed" : "unsupported",
    );
}

/**
 * True bila ada koneksi printer yang masih hidup di sesi halaman ini
 * (port serial terbuka, atau link BLE tersambung). Hanya membaca cache
 * modul — tidak pernah membuka koneksi baru, jadi halaman tidak
 * menyambung otomatis saat dimuat/di-refresh. Setelah refresh, cache
 * modul kosong dan hasilnya false sampai pengguna menekan Connect.
 */
export function isBluetoothPrinterConnected() {
    if (cachedSerialPort) {
        return Boolean(cachedSerialPort.readable && cachedSerialPort.writable);
    }
    return Boolean(cachedBleDevice?.gatt?.connected && cachedBleCharacteristic);
}

/**
 * Probe a previously granted printer without showing a chooser:
 * open a granted serial port (SPP, the primary path) or reconnect a
 * granted BLE device. Returns true when a connection is open after
 * the probe, false otherwise. Never throws and never opens a
 * chooser — when nothing granted is reachable, the caller stays
 * disconnected and the user connects manually.
 *
 * Restored from PR #17: PR #18 removed it, but the current flow
 * needs it again for the automatic reconnect on page load (unless
 * the user pressed Disconnect in this page session).
 */
export async function detectBluetoothPrinterConnection() {
    const support = bluetoothSupport();
    if (!support.secure) return false;

    if (support.serial && typeof navigator.serial?.getPorts === "function") {
        try {
            for (const port of await navigator.serial.getPorts()) {
                try {
                    cachedSerialPort = await openSerialPort(port);
                    return true;
                } catch {
                    // Granted but unreachable (printer off); try the next.
                }
            }
        } catch {
            // getPorts unsupported; fall through to BLE.
        }
    }

    if (support.bluetooth && typeof navigator.bluetooth?.getDevices === "function") {
        try {
            for (const device of await navigator.bluetooth.getDevices()) {
                try {
                    await connectBleDevice(device);
                    return true;
                } catch {
                    cachedBleDevice = null;
                    cachedBleCharacteristic = null;
                }
            }
        } catch {
            // getDevices unsupported; no granted device to reuse.
        }
    }

    return false;
}

/**
 * Subscribe to printer drop-outs (device unplugged / BLE link lost).
 * The callback runs with no arguments. Returns an unsubscribe
 * function. The serial listener is registered once per page load;
 * BLE listeners are attached to each device when it connects.
 */
export function onBluetoothPrinterDisconnect(callback) {
    disconnectListeners.add(callback);
    ensureSerialDisconnectListener();
    return () => {
        disconnectListeners.delete(callback);
    };
}

export async function disconnectBluetoothPrinter() {
    if (cachedSerialPort) {
        try {
            await cachedSerialPort.close();
        } catch {
            // Already closed; nothing to clean up.
        }
        cachedSerialPort = null;
    }
    if (cachedBleDevice?.gatt?.connected) {
        try {
            cachedBleDevice.gatt.disconnect();
        } catch {
            // Ignore; cache is cleared below either way.
        }
    }
    cachedBleDevice = null;
    cachedBleCharacteristic = null;
}

/**
 * Print an ESC/POS payload over Bluetooth. Tries Web Serial (SPP)
 * first, then Web Bluetooth (BLE). Resolves { transport, deviceName }
 * or throws BluetoothPrintError with an Indonesian, user-facing
 * message. Cancelling a chooser aborts instead of opening the next
 * chooser, so the user is never trapped in dialogs.
 */
export async function printViaBluetooth(payload, { onStatus } = {}) {
    assertSecureContext();
    const support = bluetoothSupport();

    if (!support.serial && !support.bluetooth) {
        throw new BluetoothPrintError(
            "Browser ini tidak mendukung print Bluetooth. Gunakan Chrome/Edge di Windows atau Android, atau tombol Cetak untuk print halaman.",
            "unsupported",
        );
    }

    let serialError = null;
    if (support.serial) {
        try {
            return await printViaSerial(payload, onStatus);
        } catch (error) {
            if (isCancelled(error)) {
                throw new BluetoothPrintError(
                    "Perangkat belum dipilih. Pasangkan printer Bluetooth di pengaturan perangkat, lalu coba lagi.",
                    "cancelled",
                );
            }
            serialError = error;
        }
    }

    if (support.bluetooth) {
        try {
            return await printViaBle(payload, onStatus);
        } catch (error) {
            if (error instanceof BluetoothPrintError) throw error;
            if (isCancelled(error)) {
                throw new BluetoothPrintError(
                    "Perangkat belum dipilih. Nyalakan printer dan pastikan Bluetooth aktif, lalu coba lagi.",
                    "cancelled",
                );
            }
            throw new BluetoothPrintError(
                "Gagal terhubung/mengirim ke printer Bluetooth. Pastikan printer menyala, sudah dipasangkan, dan dekat dengan perangkat, lalu coba lagi atau gunakan tombol Cetak.",
                "failed",
            );
        }
    }

    throw new BluetoothPrintError(
        serialError
            ? "Gagal terhubung/mengirim ke printer Bluetooth. Pastikan printer menyala dan sudah dipasangkan di Windows/Android, lalu coba lagi atau gunakan tombol Cetak."
            : "Browser ini tidak mendukung print Bluetooth. Gunakan Chrome/Edge di Windows atau Android, atau tombol Cetak untuk print halaman.",
        serialError ? "failed" : "unsupported",
    );
}
