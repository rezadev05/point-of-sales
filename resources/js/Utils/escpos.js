// ponytail: raw ESC/POS byte generator — no heavy lib, 58mm/80mm + cutter + drawer kick
// Upgrade path: image/logo support, codepage mapping if store sells non-ASCII heavy.

const ESC = 0x1b;
const GS = 0x1d;

function textBytes(text) {
    return Array.from(new TextEncoder().encode(text));
}

function buildReceiptBytes(data, paperSize = "80mm") {
    const width = paperSize === "58mm" ? 32 : 48;
    const bytes = [];

    // Init: ESC @, codepage off, no upside down
    bytes.push(ESC, 0x40);

    const center = (text) => {
        const pad = Math.max(0, Math.floor((width - text.length) / 2));
        bytes.push(...textBytes(" ".repeat(pad) + text + "\n"));
    };
    const leftRight = (l, r) => {
        const space = Math.max(1, width - l.length - r.length);
        bytes.push(...textBytes(l + " ".repeat(space) + r + "\n"));
    };
    const line = () => {
        bytes.push(...textBytes("-".repeat(width) + "\n"));
    };
    const emphasize = (on) => {
        bytes.push(ESC, 0x45, on ? 0x01 : 0x00);
    };

    // Header dari identitas toko saja; telepon satu, dari Profil Toko.
    if (data.show_store_name !== false) {
        emphasize(true);
        center(data.store_name || "Dikasir");
        emphasize(false);
    }
    if (data.show_store_address !== false && data.store_address) center(data.store_address.slice(0, width));
    if (data.show_store_phone !== false && data.store_phone) center(`Telp: ${data.store_phone}`);
    if (data.show_store_email !== false && data.store_email) center(`Email: ${data.store_email}`.slice(0, width));
    if (data.show_store_website !== false && data.store_website) center(data.store_website.slice(0, width));
    line();
    leftRight(`#${data.invoice}`, data.created_at || "");
    if (data.cashier) leftRight("Kasir", data.cashier);
    if (data.customer_name) leftRight("Pelanggan", data.customer_name);
    if (data.order_type_label) leftRight("Tipe", data.order_type_label);
    line();

    for (const item of data.items || []) {
        const name = `${item.qty}x ${item.name}`.slice(0, width);
        bytes.push(...textBytes(name + "\n"));
        leftRight("", data.money(item.price));
    }

    line();
    leftRight("Subtotal", data.money(data.subtotal));
    if (data.discount_total > 0) leftRight("Diskon", `-${data.money(data.discount_total)}`);
    for (const adjustment of data.adjustments || []) {
        const sign = adjustment.field_type === "subtract" ? "-" : "+";
        leftRight(String(adjustment.field_name).slice(0, width - 14), `${sign}${data.money(adjustment.amount)}`);
    }
    if (data.tax_total > 0) leftRight("PPN", data.money(data.tax_total));
    if (data.shipping_cost > 0) leftRight("Ongkir", data.money(data.shipping_cost));
    emphasize(true);
    leftRight("TOTAL", data.money(data.grand_total));
    emphasize(false);
    line();
    if (data.payment_method_label) leftRight("Bayar", data.payment_method_label);
    if (data.cash_received != null) leftRight("Tunai", data.money(data.cash_received));
    if (data.change > 0) leftRight("Kembali", data.money(data.change));
    if (data.note) bytes.push(...textBytes(`Cat: ${data.note.slice(0, width * 2)}\n`));
    line();
    if (data.qr_string) {
        center("Scan QRIS");
        // ESC/POS QR: model 2, module size, error correction M, store + print
        const qr = textBytes(data.qr_string);
        const size = paperSize === "58mm" ? 6 : 8;
        bytes.push(GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41, 0x32, 0x00);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, size);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x45, 0x31);
        const len = qr.length + 3;
        bytes.push(GS, 0x28, 0x6b, len & 0xff, (len >> 8) & 0xff, 0x31, 0x50, 0x30, ...qr);
        bytes.push(ESC, 0x61, 0x01);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x51, 0x30);
        bytes.push(ESC, 0x61, 0x00);
        center(data.money(data.grand_total));
        line();
    }
    // Urutan footer: QRIS (di atas) -> teks footer -> barcode paling bawah,
    // tanpa teks TRX/invoice di dekat barcode.
    (data.footer || "Terima kasih!").split("\n").forEach((l) => center(l.slice(0, width)));
    if (data.show_barcode !== false && data.invoice) {
        const code = textBytes(`{B${data.invoice}`);
        bytes.push(ESC, 0x61, 0x01); // center
        bytes.push(GS, 0x68, 0x50); // barcode height 80
        bytes.push(GS, 0x77, paperSize === "58mm" ? 0x02 : 0x03); // module width
        bytes.push(GS, 0x48, 0x00); // HRI off: tanpa teks kode di dekat barcode
        bytes.push(GS, 0x6b, 0x49, code.length, ...code); // CODE128
        bytes.push(ESC, 0x61, 0x00);
    }
    bytes.push(...textBytes("\n\n"));

    // Cut: GS V 66 0
    bytes.push(GS, 0x56, 0x42, 0x00);
    return new Uint8Array(bytes);
}

function drawerKickBytes(pin = 2) {
    // ESC p m t1 t2 — kick drawer pin 2, ~50ms pulse
    return new Uint8Array([ESC, 0x70, pin === 5 ? 0x01 : 0x00, 0x19, 0xfa]);
}

const USB_ACCESS_DENIED_MESSAGE =
    "Printer USB tidak bisa dibuka (Access denied). Printer kemungkinan sedang diklaim driver Windows atau aplikasi lain. Tutup aplikasi lain yang memakai printer, cabut lalu colok lagi kabel USB, lalu coba lagi. Alternatif: gunakan Cetak Bluetooth atau cetak lewat dialog browser. Jika tetap ingin cetak langsung via USB di Windows, driver printer perlu diganti ke WinUSB.";

export function mapUsbPrinterError(error) {
    const message = String(error?.message || error || "");
    if (/access denied|permission|securityerror/i.test(`${error?.name || ""} ${message}`)) {
        return new Error(USB_ACCESS_DENIED_MESSAGE);
    }
    if (error?.name === "NotFoundError" || /no device selected|cancel/i.test(message)) {
        return new Error("Pemilihan printer dibatalkan.");
    }
    // Pesan yang sudah berbahasa Indonesia dari util ini diteruskan apa adanya;
    // pesan mentah browser (Inggris) tidak ditampilkan ke user.
    if (/^(WebUSB|Tidak ditemukan|Printer|Gagal|Pemilihan)/.test(message)) {
        return error instanceof Error ? error : new Error(message);
    }
    return new Error(
        "Gagal menghubungkan printer USB. Periksa kabel dan daya printer, lalu coba lagi. Alternatif: gunakan Cetak Bluetooth atau cetak lewat dialog browser.",
    );
}

async function closeQuietly(device) {
    if (device?.opened) {
        try {
            await device.close();
        } catch {
            // Device mungkin sudah dilepas browser; tidak perlu dilaporkan.
        }
    }
    if (device) device._endpoint = undefined;
}

export async function requestPrinter() {
    if (!navigator.usb) {
        throw new Error("WebUSB tidak didukung browser ini. Gunakan Chrome/Edge.");
    }
    if (getPrinter.cached?.opened && getPrinter.cached._endpoint) {
        return getPrinter.cached;
    }
    let device;
    try {
        device = await navigator.usb.requestDevice({
            filters: [],
        });
        await configurePrinter(device);
        getPrinter.cached = device;
        return device;
    } catch (error) {
        if (getPrinter.cached === device) getPrinter.cached = undefined;
        await closeQuietly(device);
        throw mapUsbPrinterError(error);
    }
}

async function configurePrinter(device) {
    if (!device.opened) {
        await device.open();
    }
    if (device.configuration === null) {
        await device.selectConfiguration(1);
    }

    let interfaceNumber = null;
    let endpointNumber = null;
    const interfaces = device.configuration?.interfaces ?? [];
    const candidates = interfaces.flatMap((iface) =>
        iface.alternates.map((alt) => ({ iface, alt }))
    );
    const candidate =
        candidates.find(({ alt }) => alt.interfaceClass === 7) ||
        candidates.find(({ alt }) => alt.endpoints.some((e) => e.direction === "out"));
    const endpoint = candidate?.alt.endpoints.find((e) => e.direction === "out");
    if (candidate && endpoint) {
        interfaceNumber = candidate.iface.interfaceNumber;
        endpointNumber = endpoint.endpointNumber;
    }
    if (interfaceNumber === null || endpointNumber === null) {
        throw new Error("Tidak ditemukan interface output printer pada perangkat ini.");
    }
    if (!candidate.iface.claimed) {
        await device.claimInterface(interfaceNumber);
    }
    device._endpoint = endpointNumber;
}

async function getPrinter() {
    if (getPrinter.cached?.opened && getPrinter.cached._endpoint) {
        return getPrinter.cached;
    }
    if (getPrinter.cached && !getPrinter.cached.opened) {
        getPrinter.cached._endpoint = undefined;
        getPrinter.cached = undefined;
    }
    // Re-attach to previously granted device
    if (!navigator.usb) throw new Error("WebUSB tidak didukung browser ini.");
    let device;
    try {
        const devices = await navigator.usb.getDevices();
        if (devices.length === 0) return null;
        device = devices[0];
        await configurePrinter(device);
        getPrinter.cached = device;
        return device;
    } catch (error) {
        if (getPrinter.cached === device) getPrinter.cached = undefined;
        await closeQuietly(device);
        throw mapUsbPrinterError(error);
    }
}

export async function printBytes(bytes) {
    const device = await getPrinter();
    if (!device) throw new Error("Printer belum terhubung.");
    if (!device.opened || !device._endpoint) {
        throw new Error("Printer tidak siap menerima data. Hubungkan ulang printer.");
    }
    try {
        await device.transferOut(device._endpoint, bytes);
    } catch (error) {
        getPrinter.cached = undefined;
        device._endpoint = undefined;
        if (/access denied|permission|securityerror/i.test(`${error?.name || ""} ${error?.message || ""}`)) {
            throw mapUsbPrinterError(error);
        }
        throw new Error("Gagal mengirim data ke printer. Periksa koneksi printer.");
    }
}

export async function printReceipt(data, paperSize) {
    await printBytes(buildReceiptBytes(data, paperSize));
}

export async function kickDrawer() {
    await printBytes(drawerKickBytes());
}

export async function disconnectPrinter() {
    if (getPrinter.cached) {
        try {
            await getPrinter.cached.close();
        } finally {
            getPrinter.cached = undefined;
        }
    }
}

export function hasCachedPrinter() {
    return Boolean(getPrinter.cached?.opened);
}

export { buildReceiptBytes, drawerKickBytes };
