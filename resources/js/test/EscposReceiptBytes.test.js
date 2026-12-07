import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildReceiptBytes, disconnectPrinter, mapUsbPrinterError, packRasterBits, qrModuleSize, requestPrinter, sanitizePrinterText } from '../Utils/escpos';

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
            // QR module diperbesar: 58mm 7, 80mm 9 (GS ( k ... 0x43 size).
            const qrSizeIndex = bytes.findIndex(
                (byte, index) => byte === 0x1d && bytes[index + 1] === 0x28 && bytes[index + 5] === 0x31 && bytes[index + 6] === 0x43,
            );
            expect(bytes[qrSizeIndex + 7]).toBe(paperSize === '58mm' ? 7 : 9);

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

    it('buildReceiptBytes memakai ukuran hasil hitung untuk QRIS panjang', () => {
        const bytes = buildReceiptBytes({
            ...baseData,
            qr_string: '0'.repeat(130),
        }, '58mm');
        const qrSizeIndex = bytes.findIndex(
            (byte, index) => byte === 0x1d && bytes[index + 1] === 0x28 && bytes[index + 5] === 0x31 && bytes[index + 6] === 0x43,
        );
        expect(bytes[qrSizeIndex + 7]).toBe(6);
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
        expect(withoutLogo.findIndex(
            (byte, index) => byte === 0x1d && withoutLogo[index + 1] === 0x76,
        )).toBe(-1);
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
