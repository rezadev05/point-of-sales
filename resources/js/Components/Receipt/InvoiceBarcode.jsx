import { useEffect, useRef } from "react";
import JsBarcode from "jsbarcode";

/**
 * Barcode invoice yang benar-benar bisa discan (CODE128 asli).
 *
 * Sebelumnya struk/invoice memakai "SimpleBarcode": garis-garis acak dari
 * kode karakter, bukan encoding barcode — scanner tidak bisa membacanya.
 * Komponen ini selalu hitam di atas putih (termasuk saat dark mode) supaya
 * kontrasnya cukup untuk scanner maupun kamera HP.
 *
 * Lebar bar (width) disesuaikan pemakai karena CODE128 untuk nomor invoice
 * 14 karakter butuh ~189 modul: width 1 muat di konten 58mm (~54mm),
 * width 1,2 muat di konten 80mm (~72mm), width 2 untuk invoice lebar.
 */
export default function InvoiceBarcode({
    value,
    width = 1.2,
    height = 44,
    fontSize = 11,
    className = "",
    displayValue = true,
}) {
    const ref = useRef(null);

    useEffect(() => {
        if (!ref.current || !value) return;
        try {
            JsBarcode(ref.current, String(value), {
                format: "CODE128",
                width,
                height,
                displayValue,
                fontSize,
                margin: 4,
                background: "#ffffff",
                lineColor: "#000000",
            });
        } catch (e) {
            console.error("Barcode generation error:", e);
        }
    }, [value, width, height, fontSize, displayValue]);

    if (!value) return null;

    return (
        <div
            className={`mt-2 flex justify-center ${className}`}
            style={{ backgroundColor: "#ffffff" }}
        >
            <svg ref={ref} style={{ backgroundColor: "#ffffff" }} />
        </div>
    );
}
