// ponytail: raw ESC/POS byte generator — no heavy lib, 58mm/80mm + cutter + drawer kick
// Upgrade path: image/logo support, codepage mapping if store sells non-ASCII heavy.

const ESC = 0x1b;
const GS = 0x1d;

function textBytes(text) {
    return Array.from(new TextEncoder().encode(text));
}

function buildReceiptBytes(data, paperSize = "80mm") {
    const is58 = paperSize === "58mm";
    const width = is58 ? 32 : 48;
    const bytes = [];

    // Init: ESC @
    bytes.push(ESC, 0x40);

    const pushText = (text) => bytes.push(...textBytes(text + "\n"));
    const center = (text) => {
        // Bungkus teks panjang (alamat toko) seperti PDF, bukan dipotong.
        const words = String(text ?? "").split(/\s+/).filter(Boolean);
        const lines = [];
        let current = "";
        for (const word of words) {
            if (current && current.length + 1 + word.length > width) {
                lines.push(current);
                current = word;
            } else {
                current = current ? `${current} ${word}` : word;
            }
            while (current.length > width) {
                lines.push(current.slice(0, width));
                current = current.slice(width);
            }
        }
        if (current) lines.push(current);
        (lines.length ? lines : [""]).forEach((lineText) => {
            const pad = Math.max(0, Math.floor((width - lineText.length) / 2));
            pushText(" ".repeat(pad) + lineText);
        });
    };
    const leftRight = (l, r) => {
        const left = String(l ?? "");
        const right = String(r ?? "");
        const space = Math.max(1, width - left.length - right.length);
        pushText(left + " ".repeat(space) + right);
    };
    // Garis gaya PDF POS lama: 80mm "=" utama + "-" sebelum rincian total,
    // 58mm "-" untuk semua. Lebar mengikuti karakter printer (32/48).
    const mainLine = () => pushText((is58 ? "-" : "=").repeat(width));
    const dashLine = () => pushText("-".repeat(width));
    const emphasize = (on) => {
        bytes.push(ESC, 0x45, on ? 0x01 : 0x00);
    };
    const money = data.money || ((v) => `Rp${Number(v || 0).toLocaleString("id-ID")}`);

    // Header Profil Toko (nama/alamat/telepon/email/website-sosmed); logo
    // tidak dicetak ESC/POS. Telepon hanya satu: nomor toko.
    if (data.show_store_name !== false) {
        emphasize(true);
        center(data.store_name || "Dikasir");
        emphasize(false);
    }
    if (data.show_store_address !== false && data.store_address) center(data.store_address);
    if (data.show_store_phone !== false && data.store_phone) center(`Telp: ${data.store_phone}`);
    if (data.show_store_email !== false && data.store_email) center(`Email: ${data.store_email}`);
    if (data.show_store_website !== false && data.store_website) center(data.store_website);
    mainLine();
    leftRight("No:", data.invoice || "");
    if (data.created_at) leftRight("Tgl:", data.created_at);
    leftRight("Kasir:", data.cashier || "-");
    leftRight("Pelanggan:", data.customer_name || "Umum");
    if (data.order_type_label) leftRight("Tipe:", data.order_type_label);
    mainLine();

    for (const item of data.items || []) {
        emphasize(true);
        pushText(String(item.name ?? "Item").slice(0, width));
        emphasize(false);
        for (const modifier of item.modifiers || []) {
            const delta = Number(modifier.price_delta || 0);
            const suffix = delta === 0 ? "" : ` (${delta > 0 ? "+" : "-"}${money(Math.abs(delta))})`;
            pushText(`  + ${modifier.name}${suffix}`.slice(0, width));
        }
        if (item.pricing_rule_kind === "buy_x_get_y" && Number(item.discount_total || 0) > 0) {
            // Item get tidak tersimpan sebagai detail terpisah: qty gratis
            // diturunkan dari discount_total / harga dasar per unit.
            const itemQty = Number(item.qty) || 1;
            const baseUnit = Number(item.base_unit_price || 0);
            const freeQty = Math.min(
                itemQty,
                Math.max(1, baseUnit > 0 ? Math.round(Number(item.discount_total) / baseUnit) : itemQty),
            );
            pushText(`  + Hadiah promo: ${freeQty}x GRATIS`.slice(0, width));
        }
        if (item.note) pushText(`  Catatan: ${item.note}`.slice(0, width));
        if (Number(item.discount_total || 0) > 0 && (item.pricing_group_label || item.pricing_rule_name)) {
            leftRight(`Promo: ${item.pricing_group_label || item.pricing_rule_name}`, money(item.base_unit_price));
        }
        const qty = Number(item.qty) || 1;
        const unitPrice = Number(item.unit_price || 0) || Number(item.price || 0) / qty;
        leftRight(`${qty}x @ ${money(unitPrice)}`, money(item.price));
    }

    dashLine();
    leftRight("Subtotal", money(data.subtotal));
    if (Number(data.promo_discount_total || 0) > 0) leftRight("Promo", `-${money(data.promo_discount_total)}`);
    // discount_total lama = gabungan; hanya dipakai bila rincian baru tidak ada.
    const manualDiscount = data.manual_discount_total ?? data.discount_total ?? 0;
    if (Number(manualDiscount) > 0) leftRight("Diskon", `-${money(manualDiscount)}`);
    if (Number(data.voucher_discount_total || 0) > 0) leftRight("Voucher", `-${money(data.voucher_discount_total)}`);
    if (Number(data.loyalty_discount_total || 0) > 0) leftRight("Redeem Poin", `-${money(data.loyalty_discount_total)}`);
    for (const adjustment of data.adjustments || []) {
        const sign = adjustment.field_type === "subtract" ? "-" : "+";
        leftRight(String(adjustment.field_name).slice(0, width - 14), `${sign}${money(adjustment.amount)}`);
    }
    if (Number(data.shipping_cost || 0) > 0) leftRight("Ongkir", money(data.shipping_cost));
    if (Number(data.tax_total || 0) > 0) {
        leftRight(data.tax_rate ? `Pajak (PPN ${Number(data.tax_rate).toFixed(0)}%)` : "PPN", `+${money(data.tax_total)}`);
    }
    emphasize(true);
    leftRight("TOTAL", money(data.grand_total));
    emphasize(false);
    if (data.tenders?.length) {
        for (const tender of data.tenders) {
            leftRight(tender.label || tender.method, money(tender.amount));
            if (Number(tender.change || 0) > 0) leftRight("Kembali", money(tender.change));
        }
    } else if (data.payment_method_label) {
        const paid = data.cash_received != null && Number(data.cash_received) > 0
            ? data.cash_received
            : data.grand_total;
        leftRight(`Bayar (${String(data.payment_method_label).toUpperCase()})`, money(paid));
        if (Number(data.change || 0) > 0) {
            emphasize(true);
            leftRight("Kembali", money(data.change));
            emphasize(false);
        }
    }
    mainLine();
    if (data.note) pushText(`Cat: ${String(data.note).slice(0, width - 5)}`);
    if (data.qr_string) {
        emphasize(true);
        center("Scan QRIS !");
        emphasize(false);
        // ESC/POS QR: model 2, module size diperbesar (58mm 6->7, 80mm 8->9,
        // tetap muat lebar cetak), error correction M, store + print
        const qr = textBytes(data.qr_string);
        const size = is58 ? 7 : 9;
        bytes.push(GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41, 0x32, 0x00);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, size);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x45, 0x31);
        const len = qr.length + 3;
        bytes.push(GS, 0x28, 0x6b, len & 0xff, (len >> 8) & 0xff, 0x31, 0x50, 0x30, ...qr);
        bytes.push(ESC, 0x61, 0x01);
        bytes.push(GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x51, 0x30);
        bytes.push(ESC, 0x61, 0x00);
        center(money(data.grand_total));
        center("Pembayaran Non Tunai");
    }
    // Urutan footer: QRIS (di atas) -> teks footer -> barcode paling bawah,
    // tanpa teks TRX/invoice di dekat barcode.
    (data.footer || "Terima kasih!").split("\n").forEach((l) => center(l));
    if (data.show_barcode !== false && data.invoice) {
        const code = textBytes(`{B${data.invoice}`);
        bytes.push(ESC, 0x61, 0x01); // center
        bytes.push(GS, 0x68, 0x50); // barcode height 80
        bytes.push(GS, 0x77, is58 ? 0x02 : 0x03); // module width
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
