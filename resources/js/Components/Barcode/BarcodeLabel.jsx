import { useRef } from "react";
import JsBarcode from "jsbarcode";
import { useEffect } from "react";
import { formatCurrency } from "@/Utils/format";

const MM_TO_PX = 96 / 25.4;

// Lebar konten label di jendela cetak, tempat barcode benar-benar dicetak:
// sel label dikurangi padding 2mm tiap sisi (aturan .barcode-label di
// print window). 50x30 -> 46mm, 70x50 -> 66mm, 100x50 -> 96mm.
const CONTENT_WIDTH_PX = {
    "50x30": 46 * MM_TO_PX,
    "70x50": 66 * MM_TO_PX,
    "100x50": 96 * MM_TO_PX,
};

// Quiet zone minimal di tiap sisi barcode (px). JsBarcode memakai opsi
// `margin` untuk itu; tanpa quiet zone scanner tidak bisa menemukan
// awal/akhir barcode.
const QUIET_ZONE_PX = 10;

// CODE128: 11 modul per karakter + 11 (start) + 11 (checksum) + 13 (stop).
const code128Modules = (code) => 11 * String(code ?? "").length + 35;

/**
 * Lebar bar (px/modul) terbesar yang membuat barcode muat di lebar konten
 * label dengan quiet zone di kedua sisi, dibatasi lebar maksimum ukuran.
 *
 * Sebelumnya lebar bar tetap (1,5 / 2 / 2,5) sehingga SVG barcode lebih
 * lebar dari isi label (mis. kode 11 karakter di 70x50: 156 modul x 2 =
 * 312px padahal konten cuma ~249px). SVG itu lalu dijepit (flex-shrink /
 * max-w-full) sampai ke tepi sel: bar jadi sangat rapat, quiet zone
 * hilang, dan scanner tidak bisa membaca. Sekarang lebar bar dihitung dari
 * panjang kode supaya SVG muat apa adanya tanpa dijepit.
 */
function fittingBarcodeWidth(code, size, maxWidth) {
    const modules = code128Modules(code);
    if (modules <= 0) return maxWidth;
    // -1px headroom: JsBarcode membulatkan lebar encoding ke atas
    // (Math.ceil), jadi tanpa ini SVG bisa 1px lebih lebar dari konten.
    const fit = (CONTENT_WIDTH_PX[size] - 2 * QUIET_ZONE_PX - 1) / modules;
    return Math.max(0.5, Math.min(maxWidth, Math.floor(fit * 100) / 100));
}

/**
 * BarcodeLabel Component
 * Supports multiple sizes: 50x30mm (default), 70x50mm, 100x50mm
 */
export default function BarcodeLabel({
    product,
    size = "50x30", // '50x30' | '70x50' | '100x50'
    showPrice = true,
    showOngkir = false,
    ongkirAmount = 0,
}) {
    const barcodeRef = useRef(null);

    const sizes = {
        "50x30": {
            width: "50mm",
            height: "30mm",
            // Barcode lebih pendek supaya isi label muat di tinggi 30mm:
            // svg 40px + judul 2 baris + harga = ~131px > 113px (30mm),
            // sehingga isi meluber keluar dari kartu label. Dengan 32px,
            // judul 1 baris, dan padding lebih kecil, isi muat (~112px).
            barcodeWidth: 1.5,
            barcodeHeight: 32,
        },
        "70x50": {
            width: "70mm",
            height: "50mm",
            barcodeWidth: 2,
            barcodeHeight: 50,
        },
        "100x50": {
            width: "100mm",
            height: "50mm",
            barcodeWidth: 2.5,
            barcodeHeight: 60,
        },
    };

    const currentSize = sizes[size] || sizes["50x30"];
    const isSmall = size === "50x30";
    // Lebar bar dihitung dari panjang kode supaya SVG muat di lebar konten
    // label (lihat fittingBarcodeWidth di atas).
    const barcodeWidth = fittingBarcodeWidth(
        product?.barcode,
        size,
        currentSize.barcodeWidth
    );

    useEffect(() => {
        if (barcodeRef.current && product?.barcode) {
            try {
                JsBarcode(barcodeRef.current, product.barcode, {
                    format: "CODE128",
                    width: barcodeWidth,
                    height: currentSize.barcodeHeight,
                    displayValue: true,
                    fontSize: 12,
                    margin: QUIET_ZONE_PX,
                    background: "#ffffff",
                });
            } catch (e) {
                console.error("Barcode generation error:", e);
            }
        }
    }, [product?.barcode, barcodeWidth, currentSize.barcodeHeight]);

    if (!product) return null;

    return (
        <div
            className={`barcode-label bg-white border border-slate-300 ${isSmall ? "p-1" : "p-2"} flex flex-col items-center justify-center`}
            style={{
                width: currentSize.width,
                height: currentSize.height,
                pageBreakInside: "avoid",
            }}
        >
            {/* Product Name */}
            <p
                className={`text-center font-semibold text-slate-800 leading-tight mb-1 ${isSmall ? "line-clamp-1" : "line-clamp-2"}`}
                style={{ fontSize: size === "50x30" ? "10px" : "12px" }}
            >
                {product.title}
            </p>

            {/* Barcode: jangan dijepit. SVG dirender selebar aslinya
                (fittingBarcodeWidth) dan flexShrink: 0 mencegah flex
                container menyusutkannya sampai ke tepi sel. Inline style
                ini ikut tersalin ke jendela cetak via innerHTML. */}
            <svg ref={barcodeRef} style={{ flexShrink: 0 }} />

            {/* Price */}
            {showPrice && (
                <p
                    className="font-bold text-slate-900 mt-1"
                    style={{ fontSize: size === "50x30" ? "11px" : "14px" }}
                >
                    {formatCurrency(product.sell_price)}
                </p>
            )}

            {/* Ongkir */}
            {showOngkir && ongkirAmount > 0 && (
                <p
                    className="text-slate-500 mt-0.5"
                    style={{ fontSize: size === "50x30" ? "8px" : "10px" }}
                >
                    + Ongkir {formatCurrency(ongkirAmount)}
                </p>
            )}
        </div>
    );
}

/**
 * Generate multiple barcode labels for printing
 */
export function BarcodeLabelGrid({
    products = [],
    size = "50x30",
    showPrice = true,
    showOngkir = false,
    ongkirAmount = 0,
    copies = 1,
}) {
    // Generate array with copies
    const labelsToRender = products.flatMap((product) =>
        Array(copies).fill(product)
    );

    const gridCols = {
        "50x30": "repeat(4, 50mm)",
        "70x50": "repeat(3, 70mm)",
        "100x50": "repeat(2, 100mm)",
    };

    return (
        <div
            className="barcode-grid"
            style={{
                display: "grid",
                gridTemplateColumns: gridCols[size] || gridCols["50x30"],
                gap: "2mm",
            }}
        >
            {labelsToRender.map((product, index) => (
                <BarcodeLabel
                    key={`${product.id}-${index}`}
                    product={product}
                    size={size}
                    showPrice={showPrice}
                    showOngkir={showOngkir}
                    ongkirAmount={ongkirAmount}
                />
            ))}
        </div>
    );
}
