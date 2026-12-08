import { afterEach, describe, expect, it, vi } from 'vitest';
import QRCode from 'qrcode-generator';
import { buildReceiptBytes, disconnectPrinter, mapUsbPrinterError, packRasterBits, qrModuleSize, rasterizeQrCode, requestPrinter, sanitizePrinterText } from '../Utils/escpos';

const baseData = {
    store_name: 'Dcelup Pamarican',
    store_address: 'Jl. Raya Pamarican',
    store_phone: '081234567890',
    store_email: 'halo@dcelup.id',
    store_website: '@dcelup',
    invoice: 'TRX-20261206-001',
    created_at: '06/12/2026 15:00',
    items: [{ qty: 1, name: 'Ayam Crispy', price: 15000 }],
    money: (v) => `Rp${Number(v || 0).toLocaleString('id-ID')}`,
    subtotal: 15000,
    discount_total: 0,
    adjustments: [],
    tax_total: 0,
    shipping_cost: 0,
    grand_total: 15000,
    payment_method_label: 'QRIS',
    cash_received: null,
    change: 0,
    footer: 'Sampai jumpa lagi',
    qr_string: '000201010212',
};

function decode(bytes) {
    return new TextDecoder().decode(bytes);
}

// Blok gambar GS v 0 pertama (0x1d 0x76 0x30 m xL xH yL yH data...).
function findGsV0(bytes) {
    const index = bytes.findIndex(
        (byte, i) => byte === 0x1d && bytes[i + 1] === 0x76 && bytes[i + 2] === 0x30,
    );
    if (index === -1) return null;
    const rowBytes = bytes[index + 4] | (bytes[index + 5] << 8);
    const height = bytes[index + 6] | (bytes[index + 7] << 8);
    return {
        index,
        rowBytes,
        height,
        data: bytes.slice(index + 8, index + 8 + rowBytes * height),
    };
}

function findAllGsV0(bytes) {
    const blocks = [];
    let from = 0;
    for (;;) {
        const found = findGsV0(bytes.slice(from));
        if (!found) return blocks;
        blocks.push({ ...found, index: found.index + from });
        from += found.index + 8 + found.rowBytes * found.height;
    }
}

// Perintah cetak QR GS ( k (fn 0x51) — hanya ada bila raster gagal (fallback).
function findQrPrintCommand(bytes) {
    return bytes.findIndex(
        (byte, index) => byte === 0x1d && bytes[index + 1] === 0x28 && bytes[index + 5] === 0x31 && bytes[index + 6] === 0x51,
    );
}

function bitAt(block, x, y) {
    return (block.data[y * block.rowBytes + (x >> 3)] & (0x80 >> (x & 7))) !== 0;
}

describe('buildReceiptBytes', () => {
    it.each(['58mm', '80mm'])(
        'header Profil Toko, urutan QRIS -> footer -> barcode tanpa TRX dekat barcode (%s)',
        (paperSize) => {
            const bytes = buildReceiptBytes(baseData, paperSize);
            const text = decode(bytes);

            expect(text).toContain('Dcelup Pamarican');
            expect(text).toContain('Telp: 081234567890');
            expect(text.match(/081234567890/g)).toHaveLength(1);
            expect(text).toContain('Email: halo@dcelup.id');
            expect(text).toContain('@dcelup');

            // Struktur sama PDF POS lama: garis utama, No/Tgl, item qtyx @, Bayar (QRIS).
            expect(text).toContain(paperSize === '58mm' ? '-'.repeat(32) : '='.repeat(48));
            expect(text).toContain('No:');
            expect(text).toContain('1x @ Rp15.000');
            expect(text).toContain('Bayar (QRIS)');
            expect(text).toContain('Pembayaran Non Tunai');
            // QR dikirim sebagai raster GS v 0 (bukan GS ( k): kanvas selebar
            // kertas (58mm 384 dot = 48 byte/baris, 80mm 576 dot = 72),
            // tinggi = ukuran QR: payload 12 karakter -> versi 1 (21 modul),
            // dot 7 di 58mm (203) dan dot 9 di 80mm (261).
            const qrBlock = findGsV0(bytes);
            expect(qrBlock).not.toBeNull();
            expect(qrBlock.rowBytes).toBe(paperSize === '58mm' ? 48 : 72);
            expect(qrBlock.height).toBe(paperSize === '58mm' ? 203 : 261);
            expect(findQrPrintCommand(bytes)).toBe(-1);

            const qrisPos = text.indexOf('Scan QRIS');
            const footerPos = text.indexOf('Sampai jumpa lagi');
            expect(qrisPos).toBeGreaterThan(-1);
            expect(footerPos).toBeGreaterThan(qrisPos);

            // Barcode CODE128 (GS k 73) setelah footer, HRI mati (GS H 0).
            const barcodeIndex = bytes.findIndex(
                (byte, index) => byte === 0x1d && bytes[index + 1] === 0x6b && bytes[index + 2] === 0x49,
            );
            expect(barcodeIndex).toBeGreaterThan(footerPos);
            const hriIndex = bytes.findIndex(
                (byte, index) => byte === 0x1d && bytes[index + 1] === 0x48,
            );
            expect(bytes[hriIndex + 2]).toBe(0);
        },
    );

    it.each(['58mm', '80mm'])(
        'modifier dan hadiah buy-x-get-y tampil di Bluetooth (%s)',
        (paperSize) => {
            const text = decode(buildReceiptBytes({
                ...baseData,
                items: [{
                    qty: 3,
                    name: 'Ayam Crispy',
                    price: 30000,
                    unit_price: 10000,
                    base_unit_price: 15000,
                    discount_total: 15000,
                    pricing_rule_kind: 'buy_x_get_y',
                    pricing_group_label: 'Beli 2 Gratis 1',
                    modifiers: [{ name: 'Saus Mentai', price_delta: 2000 }],
                }],
            }, paperSize));

            expect(text).toContain('+ Saus Mentai');
            expect(text).toContain('+ Hadiah promo: 1x GRATIS');
            expect(text).toContain('Promo: Beli 2 Gratis 1');
        },
    );

    it('toggle menyembunyikan elemen header dan barcode', () => {
        const text = decode(buildReceiptBytes({
            ...baseData,
            show_store_phone: false,
            show_store_email: false,
            show_barcode: false,
        }, '58mm'));

        expect(text).not.toContain('081234567890');
        expect(text).not.toContain('halo@dcelup.id');
        expect(text).not.toContain('{BTRX');
    });
});

describe('sanitasi teks printer (simbol aneh dekat Rp)', () => {
    it('NBSP dari formatCurrency tidak jadi byte UTF-8 multi-byte', () => {
        expect(sanitizePrinterText('Rp 9.000')).toBe('Rp 9.000');
        expect(sanitizePrinterText('D’CELUP — “promo”')).toBe("D'CELUP - \"promo\"");
        expect(sanitizePrinterText('café • 100×')).toBe('caf? ? 100x');
    });

    it('struk Bluetooth dengan money formatCurrency: tanpa NBSP, semua byte < 0x80', () => {
        const bytes = buildReceiptBytes({
            ...baseData,
            items: [{ qty: 1, name: 'Ayam Crispy Original', price: 9000, unit_price: 9000 }],
            money: (v) => new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(v),
            subtotal: 9000,
            grand_total: 9000,
            qr_string: undefined,
        }, '58mm');
        const text = decode(bytes);

        expect(text).toContain('1x @ Rp 9.000');
        expect(text).toContain('Rp 9.000');
        expect(text).not.toContain(' ');
        expect(bytes.every((b) => b < 0x80)).toBe(true);
    });
});

describe('ukuran modul QR dinamis (QRIS tidak tampil di 58mm)', () => {
    it('payload pendek tetap ukuran maks, payload panjang mengecil supaya muat', () => {
        expect(qrModuleSize(14, '58mm')).toBe(7);
        expect(qrModuleSize(14, '80mm')).toBe(9);
        // QRIS dinamis ~130 karakter -> versi 8 (49 modul): 58mm 6, 80mm 9.
        expect(qrModuleSize(130, '58mm')).toBe(6);
        expect(qrModuleSize(130, '80mm')).toBe(9);
        // ~200 karakter -> versi 10 (57 modul): 58mm 5.
        expect(qrModuleSize(200, '58mm')).toBe(5);
        // ~500 karakter -> versi 17 (85 modul): 58mm 4.
        expect(qrModuleSize(500, '58mm')).toBe(4);
    });

    it('buildReceiptBytes memakai raster dengan ukuran hasil hitung untuk QRIS panjang', () => {
        // 130 karakter -> versi 8 (49 modul), dot 6 di 58mm: tinggi 342
        // (yL 86, yH 1), kanvas tetap selebar kertas (48 byte/baris).
        // Bukan lagi GS ( k.
        const bytes = buildReceiptBytes({
            ...baseData,
            qr_string: '0'.repeat(130),
        }, '58mm');
        const qrBlock = findGsV0(bytes);
        expect(qrBlock).not.toBeNull();
        expect(qrBlock.rowBytes).toBe(48);
        expect(qrBlock.height).toBe(342);
        expect(bytes[qrBlock.index + 6]).toBe(86);
        expect(bytes[qrBlock.index + 7]).toBe(1);
        expect(findQrPrintCommand(bytes)).toBe(-1);
    });
});

describe('QR QRIS sebagai raster GS v 0 (Bluetooth GOOJPRT)', () => {
    // String QRIS dinamis realistis (~150 karakter, seperti yang dihasilkan
    // dari static string + nominal + CRC).
    const dynamicQris =
        '00020101021226580011ID.DANA.WWW0118936009153154182781020931541827810303UMI520454145303360540610000055803ID5914D CELUP KRISPY6007CIAMIS61054638262070706A016304';

    it('raster memuat matriks QR yang sama dengan encoder (modul demi modul)', () => {
        const bytes = buildReceiptBytes({ ...baseData, qr_string: dynamicQris }, '58mm');
        const block = findGsV0(bytes);
        expect(block).not.toBeNull();
        // Lebar penuh kertas 58mm (384 dot = 48 byte/baris), tinggi <= 384.
        expect(block.rowBytes).toBe(48);
        expect(block.height).toBeLessThanOrEqual(384);

        const qr = QRCode(0, 'M');
        qr.addData(dynamicQris, 'Byte');
        qr.make();
        const modules = qr.getModuleCount();
        const dotSize = Math.max(3, Math.min(7, Math.floor(384 / (modules + 8))));
        const qrDots = (modules + 8) * dotSize;
        const offsetX = Math.floor((384 - qrDots) / 2);
        expect(block.height).toBe(qrDots);

        // Quiet zone: 4 modul putih di tiap sisi + atas.
        for (let y = 0; y < 4 * dotSize; y++) {
            for (let x = 0; x < 384; x += 7) expect(bitAt(block, x, y)).toBe(false);
        }
        for (let y = 0; y < block.height; y += 5) {
            for (let x = 0; x < offsetX; x += 5) expect(bitAt(block, x, y)).toBe(false);
        }
        // Tiap modul: piksel tengah sama dengan isDark encoder.
        for (let row = 0; row < modules; row++) {
            for (let col = 0; col < modules; col++) {
                const x = offsetX + (col + 4) * dotSize + Math.floor(dotSize / 2);
                const y = (row + 4) * dotSize + Math.floor(dotSize / 2);
                expect(bitAt(block, x, y)).toBe(qr.isDark(row, col));
            }
        }
    });

    it('tanpa qr_string tidak ada gambar QR maupun perintah GS ( k', () => {
        const bytes = buildReceiptBytes({ ...baseData, qr_string: undefined }, '58mm');
        expect(findGsV0(bytes)).toBeNull();
        expect(findQrPrintCommand(bytes)).toBe(-1);
        expect(decode(bytes)).not.toContain('Scan QRIS');
    });

    it('rasterizeQrCode mengembalikan null untuk payload melebihi kapasitas QR', () => {
        expect(rasterizeQrCode('0'.repeat(3000), '58mm')).toBeNull();
        const short = rasterizeQrCode('000201010212', '58mm');
        expect(short).not.toBeNull();
        expect(short.width).toBe(384);
        expect(short.height).toBe(203);
    });

    it('payload terlalu panjang fallback ke GS ( k tanpa throw', () => {
        let bytes;
        expect(() => {
            bytes = buildReceiptBytes({ ...baseData, qr_string: '0'.repeat(3000) }, '58mm');
        }).not.toThrow();
        expect(findGsV0(bytes)).toBeNull();
        expect(findQrPrintCommand(bytes)).toBeGreaterThan(-1);
    });
});

describe('raster logo (GS v 0)', () => {
    it('packRasterBits mengemas MSB-first per baris', () => {
        // 8x2 hitam semua -> 0xFF per baris.
        expect(Array.from(packRasterBits(new Uint8Array(16).fill(0), 8, 2))).toEqual([0xff, 0xff]);
        // 10 lebar: baris 10 piksel hitam -> 2 byte (0xFF 0xC0).
        const ten = new Uint8Array(10).fill(0);
        expect(Array.from(packRasterBits(ten, 10, 1))).toEqual([0xff, 0xc0]);
        // Piksel putih semua -> 0x00.
        expect(Array.from(packRasterBits(new Uint8Array(8).fill(255), 8, 1))).toEqual([0x00]);
    });

    it('logo raster dikirim GS v 0 sebelum nama toko; toggle mati -> tidak dikirim', () => {
        const raster = { width: 16, height: 2, bytes: new Uint8Array([0xff, 0xff, 0xff, 0xff]) };
        const bytes = buildReceiptBytes({ ...baseData, logo_raster: raster }, '58mm');
        const gsIndex = bytes.findIndex(
            (byte, index) => byte === 0x1d && bytes[index + 1] === 0x76 && bytes[index + 2] === 0x30,
        );
        expect(gsIndex).toBeGreaterThan(-1);
        expect(bytes[gsIndex + 4]).toBe(2); // xL: 16 dot = 2 byte/baris
        expect(bytes[gsIndex + 6]).toBe(2); // yL: 2 baris
        expect(decode(bytes).indexOf('Dcelup Pamarican')).toBeGreaterThan(gsIndex);

        const withoutLogo = buildReceiptBytes({ ...baseData, show_logo: false, logo_raster: raster }, '58mm');
        // Logo tidak dikirim, tapi QR tetap dikirim sebagai GS v 0 (satu
        // blok, setelah nama toko) — toggle logo tidak mematikan QR.
        const remainingBlocks = findAllGsV0(withoutLogo);
        expect(remainingBlocks).toHaveLength(1);
        expect(decode(withoutLogo).indexOf('Dcelup Pamarican')).toBeLessThan(remainingBlocks[0].index);
    });
});

describe('error printer USB', () => {
    afterEach(async () => {
        await disconnectPrinter();
        vi.unstubAllGlobals();
    });

    it('memetakan Access denied menjadi pesan Indonesia yang bisa ditindaklanjuti', () => {
        const mapped = mapUsbPrinterError(
            new Error("Failed to execute 'open' on 'USBDevice': Access denied."),
        );

        expect(mapped.message).toContain('diklaim driver Windows');
        expect(mapped.message).toContain('Cetak Bluetooth');
        expect(mapped.message).toContain('WinUSB');
        expect(mapped.message).not.toContain('Failed to execute');
    });

    it('requestPrinter tidak menampilkan pesan mentah saat open ditolak', async () => {
        const device = {
            opened: false,
            open: vi.fn(async () => {
                throw new Error("Failed to execute 'open' on 'USBDevice': Access denied.");
            }),
            close: vi.fn(async () => {}),
        };
        vi.stubGlobal('navigator', {
            usb: { requestDevice: vi.fn(async () => device) },
        });

        await expect(requestPrinter()).rejects.toThrow(/diklaim driver Windows/);
        await expect(requestPrinter()).rejects.not.toThrow(/Failed to execute/);
    });

    it('device yang sudah opened dan claimed tidak di-open/claim dua kali', async () => {
        const device = {
            opened: true,
            configuration: {
                interfaces: [{
                    interfaceNumber: 0,
                    claimed: true,
                    alternates: [{
                        interfaceClass: 7,
                        endpoints: [{ direction: 'out', endpointNumber: 1 }],
                    }],
                }],
            },
            open: vi.fn(async () => {}),
            claimInterface: vi.fn(async () => {}),
            close: vi.fn(async () => { device.opened = false; }),
        };
        vi.stubGlobal('navigator', {
            usb: { requestDevice: vi.fn(async () => device) },
        });

        await expect(requestPrinter()).resolves.toBe(device);
        expect(device.open).not.toHaveBeenCalled();
        expect(device.claimInterface).not.toHaveBeenCalled();
        expect(device._endpoint).toBe(1);
    });
});

describe('buildReceiptBytes PPN inclusive', () => {
    it('inclusive tampil Termasuk PPN tanpa tanda tambah, exclusive dengan tanda tambah', () => {
        const text = decode(
            buildReceiptBytes(
                {
                    ...baseData,
                    subtotal: 21100,
                    tax_rate: 11,
                    tax_total: 2200,
                    tax_exclusive_total: 1100,
                    tax_inclusive_total: 1100,
                    grand_total: 22200,
                    qr_string: null,
                },
                '80mm',
            ),
        );

        expect(text).toContain('Pajak (PPN 11%)');
        expect(text).toContain('+Rp1.100');
        expect(text).toContain('Termasuk PPN 11%');
        expect(text).not.toContain('+Rp2.200');
    });
});
