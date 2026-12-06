import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildReceiptBytes, disconnectPrinter, mapUsbPrinterError, requestPrinter } from '../Utils/escpos';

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
