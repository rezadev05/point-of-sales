// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import ThermalReceipt, {
    ThermalReceipt58mm,
} from '../Components/Receipt/ThermalReceipt';

globalThis.route = (name, params) => `/${name}/${params ?? ''}`;

const transaction = {
    invoice: 'TRX-1',
    created_at: '2026-12-06T12:00:00+07:00',
    cashier: { name: 'Kasir' },
    customer: { name: 'Umum' },
    grand_total: 13000,
    cash: 13000,
    change: 0,
    payment_method: 'qris',
    qr_string: 'qris-dinamis',
    details: [
        {
            id: 1,
            qty: 1,
            price: 13000,
            unit_price: 13000,
            base_unit_price: 15000,
            discount_total: 2000,
            pricing_rule_name: 'Promo contoh',
            product: { title: 'Ayam Crispy Original' },
        },
    ],
};

describe('ThermalReceipt QRIS dan produk tambahan', () => {
    it.each([
        ['80mm', ThermalReceipt, '48mm'],
        ['58mm', ThermalReceipt58mm, '42mm'],
    ])(
        'QR %s dari data URI qr_svg (tanpa fetch endpoint) dengan ruang persegi ter-reserve, modifier + hadiah buy-x-get-y tampil',
        (paperSize, Receipt, qrSize) => {
            render(
                <Receipt
                    transaction={{
                        ...transaction,
                        qr_svg: 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
                        details: [
                            {
                                id: 1,
                                qty: 3,
                                price: 30000,
                                unit_price: 10000,
                                base_unit_price: 15000,
                                discount_total: 15000,
                                pricing_rule_kind: 'buy_x_get_y',
                                pricing_group_label: 'Beli 2 Gratis 1',
                                product: { title: 'Ayam Crispy Original' },
                                modifiers: [
                                    { id: 1, name: 'Saus Mentai', price_delta: 2000 },
                                    { id: 2, name: 'Tanpa Sambal', price_delta: 0 },
                                ],
                            },
                        ],
                    }}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );

            const qr = screen.getByAltText('QRIS');
            expect(qr.getAttribute('src')).toBe(
                'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
            );
            expect(qr.style.width).toBe(qrSize);
            expect(qr.style.height).toBe(qrSize);
            expect(screen.getByText(/\+ Saus Mentai/)).toBeInTheDocument();
            expect(screen.getByText(/\+ Tanpa Sambal/)).toBeInTheDocument();
            expect(screen.getByText('+ Hadiah promo: 1x GRATIS')).toBeInTheDocument();
            // Urutan footer tetap: QRIS -> footer text -> barcode.
            const text = document.body.textContent;
            expect(text.indexOf('Scan QRIS')).toBeLessThan(text.indexOf('Terima kasih'));
        },
    );
});

describe('ThermalReceipt dark mode', () => {
    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])('preview %s selalu kertas putih dengan teks hitam', (paperSize, Receipt) => {
        const { container } = render(
            <div className="dark bg-slate-950 text-white">
                <Receipt
                    transaction={transaction}
                    storeName="D'Celup Chicken Crispy"
                    storeWebsite="@dcc.kth"
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />
            </div>,
        );

        const receipt = container.querySelector('.thermal-receipt');
        expect(receipt).toHaveClass('bg-white');
        expect(receipt).toHaveClass('text-black');
        expect(receipt.className).toContain('[&_*]:text-black');
        expect(receipt.style.width).toBe(paperSize);
        expect(receipt.style.colorScheme).toBe('light');
        expect(screen.getByText("D'Celup Chicken Crispy")).toBeInTheDocument();
        expect(screen.getByText('@dcc.kth')).toBeInTheDocument();
        expect(screen.getByText(/Promo:/).closest('div')).toHaveClass('text-black');
        expect(screen.getByText('Scan QRIS !')).toBeInTheDocument();
        expect(screen.getByAltText('QRIS')).toHaveClass('bg-white');
        expect(receipt.querySelectorAll('.bg-black').length).toBe(0);
        // Barcode asli CODE128 (bukan garis dekoratif): SVG dengan rect bar
        // hitam di atas latar putih, TANPA nomor transaksi di bawahnya
        // (permintaan Reza); nomor hanya tampil sekali di baris "No:".
        const barcodeSvg = receipt.querySelector('svg');
        expect(barcodeSvg).not.toBeNull();
        expect(barcodeSvg.querySelectorAll('rect').length).toBeGreaterThan(20);
        expect(barcodeSvg.querySelector('text')).toBeNull();
        expect(receipt.textContent.split('TRX-1').length - 1).toBe(1);
        expect(barcodeSvg.parentElement.style.backgroundColor).toBe(
            'rgb(255, 255, 255)',
        );
        const separators = receipt.querySelectorAll('.receipt-separator');
        expect(separators).toHaveLength(5);
        separators.forEach((separator) => {
            expect(separator).toHaveClass('text-center');
            expect(separator).toHaveClass('whitespace-nowrap');
            expect(separator).toHaveClass('overflow-hidden');
            expect(separator.style.fontSize).toBe('3.75mm');
            expect(separator.textContent).toMatch(
                paperSize === '58mm' ? /^-{24}$/ : /^[=-]{32}$/,
            );
        });
    });
});

describe('ThermalReceipt baris Bayar', () => {
    const baseItem = {
        id: 1,
        qty: 1,
        price: 9000,
        unit_price: 9000,
        base_unit_price: 9000,
        discount_total: 0,
        product: { title: 'Ayam Crispy Original' },
    };
    const makeTx = (overrides = {}) => ({
        invoice: 'TRX-BAYAR',
        created_at: '2026-12-08T10:38:00+07:00',
        cashier: { name: 'John Doe' },
        customer: { name: 'Lina' },
        grand_total: 9000,
        cash: 0,
        change: 0,
        payment_method: 'qris',
        payment_status: 'paid',
        details: [baseItem],
        ...overrides,
    });
    // formatCurrency memakai spasi non-breaking (Intl id-ID): normalisasi
    // supaya ekspektasi 'Rp 9.000' bisa dicocokkan.
    const paymentRowText = (label) =>
        screen
            .getByText(label)
            .closest('div')
            .textContent.replace(/\u00A0/g, ' ');

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])(
        'QRIS lunas tanpa tender (cash 0): Bayar (QRIS) menampilkan total, bukan Rp 0 — %s',
        (paperSize, Receipt) => {
            render(
                <Receipt
                    transaction={makeTx({ payment_method: 'qris', cash: 0 })}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );
            expect(paymentRowText('Bayar (QRIS)')).toContain('Rp 9.000');
        },
    );

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])(
        'Transfer bank lunas tanpa tender (cash 0): Bayar (TRANSFER BANK) menampilkan total — %s',
        (paperSize, Receipt) => {
            render(
                <Receipt
                    transaction={makeTx({ payment_method: 'bank_transfer', cash: 0 })}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );
            expect(paymentRowText('Bayar (TRANSFER BANK)')).toContain('Rp 9.000');
        },
    );

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])(
        'Tunai: Bayar menampilkan uang diterima dan Kembali tampil bila ada — %s',
        (paperSize, Receipt) => {
            render(
                <Receipt
                    transaction={makeTx({ payment_method: 'cash', cash: 15000, change: 6000 })}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );
            expect(paymentRowText('Bayar (TUNAI)')).toContain('Rp 15.000');
            expect(paymentRowText('Kembali')).toContain('Rp 6.000');
        },
    );

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])(
        'Split dengan tender: tiap tipe pembayaran tampil dengan jumlahnya — %s',
        (paperSize, Receipt) => {
            render(
                <Receipt
                    transaction={makeTx({
                        payment_method: 'split',
                        cash: 5000,
                        tenders: [
                            { id: 1, method: 'cash', amount: 5000, cash_received: 5000, change: 0 },
                            { id: 2, method: 'qris', amount: 4000 },
                        ],
                    })}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );
            expect(paymentRowText('TUNAI')).toContain('Rp 5.000');
            expect(paymentRowText('QRIS')).toContain('Rp 4.000');
        },
    );

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])(
        'Piutang: label kembali ke awal (TUNAI, bukan PIUTANG) dan jumlah total — %s',
        (paperSize, Receipt) => {
            render(
                <Receipt
                    transaction={makeTx({ payment_method: 'pay_later', payment_status: 'unpaid', cash: 0 })}
                    receiptSettings={{ footerText: 'Terima kasih' }}
                />,
            );
            expect(paymentRowText('Bayar (TUNAI)')).toContain('Rp 9.000');
            expect(screen.queryByText(/PIUTANG/)).not.toBeInTheDocument();
        },
    );
});

describe('ThermalReceipt Tipe pesanan', () => {
    const baseItem = {
        id: 1,
        qty: 1,
        price: 9000,
        unit_price: 9000,
        base_unit_price: 9000,
        discount_total: 0,
        product: { title: 'Ayam Crispy Original' },
    };
    const makeTx = (overrides = {}) => ({
        invoice: 'TRX-TIPE',
        created_at: '2026-12-08T10:38:00+07:00',
        cashier: { name: 'John Doe' },
        customer: { name: 'Lina' },
        grand_total: 9000,
        cash: 0,
        change: 0,
        payment_method: 'qris',
        payment_status: 'paid',
        details: [baseItem],
        ...overrides,
    });

    it.each([
        ['80mm', ThermalReceipt],
        ['58mm', ThermalReceipt58mm],
    ])('order_type tampil sebagai baris "Tipe:" seperti Bluetooth — %s', (paperSize, Receipt) => {
        render(
            <Receipt
                transaction={makeTx({ order_type: 'takeaway' })}
                receiptSettings={{ footerText: 'Terima kasih' }}
            />,
        );
        const row = screen.getByText('Tipe:').closest('div');
        expect(row.textContent).toContain('Bawa Pulang');
        // Urutan sama seperti Bluetooth: setelah Pelanggan.
        const text = document.body.textContent;
        expect(text.indexOf('Pelanggan:')).toBeLessThan(text.indexOf('Tipe:'));
        expect(text.indexOf('Tipe:')).toBeLessThan(text.indexOf('Ayam Crispy Original'));
    });

    it.each([
        ['in_store', 'Di Tempat'],
        ['delivery', 'Diantar'],
    ])('order_type %s tampil "%s"', (orderType, label) => {
        render(
            <ThermalReceipt
                transaction={makeTx({ order_type: orderType })}
                receiptSettings={{ footerText: 'Terima kasih' }}
            />,
        );
        expect(screen.getByText('Tipe:').closest('div').textContent).toContain(label);
    });

    it('tanpa order_type: baris Tipe tidak tampil (sama seperti Bluetooth)', () => {
        render(
            <ThermalReceipt
                transaction={makeTx({ order_type: null })}
                receiptSettings={{ footerText: 'Terima kasih' }}
            />,
        );
        expect(screen.queryByText('Tipe:')).not.toBeInTheDocument();
    });
});

describe('ThermalReceipt PPN inclusive', () => {
    it('inclusive tampil sebagai keterangan Termasuk PPN, subtotal tidak dikurang pajak inclusive', () => {
        const { container } = render(
            <ThermalReceipt
                transaction={{
                    ...transaction,
                    grand_total: 11100,
                    cash: 11100,
                    tax_rate: 11,
                    tax_total: 1100,
                    tax_exclusive_total: 0,
                    tax_inclusive_total: 1100,
                    details: [
                        {
                            id: 1,
                            qty: 1,
                            price: 11100,
                            unit_price: 11100,
                            base_unit_price: 11100,
                            discount_total: 0,
                            product: { title: 'Ayam PPN' },
                        },
                    ],
                }}
                receiptSettings={{ footerText: 'Terima kasih' }}
            />,
        );

        expect(container.textContent).toContain('Termasuk PPN 11%');
        expect(container.textContent).toContain('Subtotal');
        // Subtotal = harga produk 11.100 (bukan 10.000), total sama.
        expect(container.textContent.match(/11\.100/g)?.length).toBeGreaterThanOrEqual(3);
    });

    it('campuran exclusive dan inclusive tampil keduanya', () => {
        const { container } = render(
            <ThermalReceipt
                transaction={{
                    ...transaction,
                    grand_total: 22200,
                    cash: 22200,
                    tax_rate: 11,
                    tax_total: 2200,
                    tax_exclusive_total: 1100,
                    tax_inclusive_total: 1100,
                    details: [
                        {
                            id: 1,
                            qty: 1,
                            price: 11100,
                            unit_price: 11100,
                            base_unit_price: 11100,
                            discount_total: 0,
                            product: { title: 'Ayam Inclusive' },
                        },
                        {
                            id: 2,
                            qty: 1,
                            price: 10000,
                            unit_price: 10000,
                            base_unit_price: 10000,
                            discount_total: 0,
                            product: { title: 'Ayam Exclusive' },
                        },
                    ],
                }}
                receiptSettings={{ footerText: 'Terima kasih' }}
            />,
        );

        expect(container.textContent).toContain('PPN 11%');
        expect(container.textContent).toContain('Termasuk PPN 11%');
        expect(container.textContent).toContain('22.200');
    });
});
