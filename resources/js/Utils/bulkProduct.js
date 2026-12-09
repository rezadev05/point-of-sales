import { parseConversionFactor } from "@/Utils/format";

let rowKey = 0;

export function emptyBulkRow(defaultTaxRate = 11) {
    rowKey += 1;
    return {
        _key: `bulk-${rowKey}`,
        title: "",
        sku: "",
        barcode: "",
        category_id: "",
        buy_price: "",
        sell_price: "",
        stock: "",
        track_stock: true,
        tax_type: "exclusive",
        tax_rate: String(defaultTaxRate ?? 11),
        unit_id: "",
        conversion_factor: "1",
    };
}

export function isEmptyBulkRow(row) {
    return ["title", "sku", "barcode", "buy_price", "sell_price", "stock"].every(
        (field) => String(row[field] ?? "").trim() === ""
    );
}

const intOrEmpty = (value) =>
    value === "" || value === null || value === undefined ? value : Number(value);

// Payload satu baris untuk server: angka sebagai angka, konversi
// menerima koma desimal ("1,5") maupun titik ("1.5").
export function bulkRowPayload(row) {
    return {
        ...(row.id ? { id: row.id } : {}),
        title: row.title,
        sku: row.sku,
        barcode: row.barcode || null,
        category_id: intOrEmpty(row.category_id),
        buy_price: intOrEmpty(row.buy_price),
        sell_price: intOrEmpty(row.sell_price),
        ...(row.stock !== undefined ? { stock: intOrEmpty(row.stock) } : {}),
        track_stock: Boolean(row.track_stock),
        tax_type: row.tax_type || "exclusive",
        tax_rate: row.tax_rate === "" ? null : Number(row.tax_rate),
        unit_id: row.unit_id ? Number(row.unit_id) : null,
        conversion_factor: row.unit_id
            ? parseConversionFactor(row.conversion_factor)
            : null,
    };
}

// Error server berkunci indeks baris yang terkirim; petakan kembali ke
// indeks baris di layar (baris kosong/tidak berubah tidak ikut terkirim).
export function remapBulkErrors(errors, sentIndexes) {
    const mapped = {};
    Object.entries(errors ?? {}).forEach(([key, message]) => {
        const match = key.match(/^products\.(\d+)\.(.+)$/);
        if (match && sentIndexes[Number(match[1])] !== undefined) {
            mapped[`products.${sentIndexes[Number(match[1])]}.${match[2]}`] = message;
        } else {
            mapped[key] = message;
        }
    });
    return mapped;
}

export const PRODUCT_SORT_OPTIONS = [
    { value: "", label: "Terbaru" },
    { value: "profit_desc", label: "Profit Tertinggi" },
    { value: "profit_asc", label: "Profit Terendah" },
    { value: "price_desc", label: "Harga Tertinggi" },
    { value: "price_asc", label: "Harga Terendah" },
    { value: "name_asc", label: "Nama A ke Z" },
    { value: "name_desc", label: "Nama Z ke A" },
    { value: "stock_desc", label: "Stok Tertinggi" },
    { value: "stock_asc", label: "Stok Terendah" },
];
