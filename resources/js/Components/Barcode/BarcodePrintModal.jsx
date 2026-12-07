import { useEffect, useState, useRef } from "react";
import { BarcodeLabelGrid } from "./BarcodeLabel";
import {
    IconPrinter,
    IconBarcode,
    IconTruck,
} from "@tabler/icons-react";
import Button from "@/Components/UI/Button";
import Checkbox from "@/Components/UI/Checkbox";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Label from "@/Components/UI/Label";
import Modal from "@/Components/UI/Modal";
import Select from "@/Components/UI/Select";

const MM_TO_PX = 96 / 25.4;

// Lebar alami grid label dalam mm (kolom + gap 2mm): 50x30 -> 4x50+6,
// 70x50 -> 3x70+4, 100x50 -> 2x100+2. Grid ini lebih lebar (~764-809px)
// dari isi modal 3xl (~720px), jadi tanpa skala grid akan meluber
// keluar dari area preview.
const GRID_WIDTH_MM = {
    "50x30": 206,
    "70x50": 214,
    "100x50": 202,
};

/**
 * BarcodePrintModal - Modal for printing barcode labels
 */
export default function BarcodePrintModal({
    isOpen,
    onClose,
    products = [],
    singleProduct = null,
}) {
    const [size, setSize] = useState("70x50");
    const [showPrice, setShowPrice] = useState(true);
    const [showOngkir, setShowOngkir] = useState(false);
    const [ongkirAmount, setOngkirAmount] = useState(0);
    const [copies, setCopies] = useState(1);
    const printRef = useRef(null);
    const previewBoxRef = useRef(null);
    // Skala preview agar seluruh grid muat selebar modal tanpa terpotong
    // (transform tidak memengaruhi layout, jadi tinggi box ikut disetel).
    const [previewScale, setPreviewScale] = useState(1);
    const [previewHeight, setPreviewHeight] = useState(null);

    const productsToPrint = singleProduct ? [singleProduct] : products;

    useEffect(() => {
        const box = previewBoxRef.current;
        const grid = printRef.current;
        if (!box || !grid || typeof ResizeObserver === "undefined") {
            return undefined;
        }
        const update = () => {
            const available = box.clientWidth;
            const natural =
                grid.offsetWidth ||
                (GRID_WIDTH_MM[size] || 206) * MM_TO_PX;
            if (available <= 0 || natural <= 0) return;
            const scale = Math.min(1, available / natural);
            setPreviewScale(scale);
            if (grid.offsetHeight > 0) {
                setPreviewHeight(grid.offsetHeight * scale);
            }
        };
        update();
        const observer = new ResizeObserver(update);
        observer.observe(box);
        return () => observer.disconnect();
    }, [size, copies, showPrice, showOngkir, ongkirAmount, productsToPrint.length]);

    const handlePrint = () => {
        const printContent = printRef.current;
        if (!printContent) return;

        const printWindow = window.open("", "_blank");
        printWindow.document.write(`
            <!DOCTYPE html>
            <html>
            <head>
                <title>Print Barcode</title>
                <style>
                    @page {
                        size: A4;
                        margin: 5mm;
                    }
                    body {
                        font-family: Arial, sans-serif;
                        margin: 0;
                        padding: 0;
                    }
                    .barcode-grid {
                        display: grid;
                        gap: 2mm;
                    }
                    .barcode-label {
                        border: 1px solid #ccc;
                        padding: 2mm;
                        display: flex;
                        flex-direction: column;
                        align-items: center;
                        justify-content: center;
                        page-break-inside: avoid;
                        background: white;
                    }
                </style>
            </head>
            <body>
                ${printContent.innerHTML}
                <script>
                    setTimeout(() => {
                        window.print();
                        window.close();
                    }, 500);
                </script>
            </body>
            </html>
        `);
        printWindow.document.close();
    };

    return (
        <Modal
            open={isOpen}
            onClose={onClose}
            size="3xl"
            title={
                <span className="flex items-center gap-2">
                    <IconBarcode size={24} className="text-primary-500" />
                    Cetak Barcode
                    <span className="rounded-full bg-primary-100 px-2 py-0.5 text-xs font-medium text-primary-600 dark:bg-primary-900/30 dark:text-primary-400">
                        {productsToPrint.length} produk
                    </span>
                </span>
            }
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>
                        Batal
                    </Button>
                    <Button onClick={handlePrint}>
                        <IconPrinter size={18} />
                        Cetak
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <div className="grid grid-cols-2 gap-4 rounded-xl border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-800/50 md:grid-cols-4">
                    <Field label="Ukuran Label">
                        <Select
                            value={size}
                            onChange={(e) => setSize(e.target.value)}
                        >
                            <option value="50x30">50 x 30 mm</option>
                            <option value="70x50">70 x 50 mm</option>
                            <option value="100x50">100 x 50 mm</option>
                        </Select>
                    </Field>

                    <Field label="Jumlah per Produk">
                        <Input
                            type="number"
                            min="1"
                            max="100"
                            value={copies}
                            onChange={(e) => setCopies(Number(e.target.value))}
                        />
                    </Field>

                    <div className="flex h-9 items-center gap-2 self-end">
                        <Checkbox
                            id="showPrice"
                            checked={showPrice}
                            onChange={(e) => setShowPrice(e.target.checked)}
                        />
                        <Label
                            htmlFor="showPrice"
                            className="text-sm text-slate-700 dark:text-slate-300"
                        >
                            Tampilkan Harga
                        </Label>
                    </div>

                    <div className="flex h-9 items-center gap-2 self-end">
                        <Checkbox
                            id="showOngkir"
                            checked={showOngkir}
                            onChange={(e) => setShowOngkir(e.target.checked)}
                        />
                        <Label
                            htmlFor="showOngkir"
                            className="text-sm text-slate-700 dark:text-slate-300"
                        >
                            Tampilkan Ongkir
                        </Label>
                    </div>
                </div>

                {showOngkir && (
                    <Field
                        label={
                            <span className="inline-flex items-center gap-1">
                                <IconTruck size={14} />
                                Nominal Ongkir
                            </span>
                        }
                        className="w-48"
                    >
                        <Input
                            type="number"
                            min="0"
                            value={ongkirAmount}
                            onChange={(e) => setOngkirAmount(Number(e.target.value))}
                            placeholder="Contoh: 15000"
                        />
                    </Field>
                )}

                {/* Preview tanpa card: sebelumnya grid label (764-809px)
                    dibungkus card berbatas di dalam modal yang lebih sempit,
                    sehingga card tidak bisa meng-cover barcode dan label
                    meluber terpotong. Sekarang grid diskalakan agar muat
                    selebar modal; transform ada di luar printRef sehingga
                    hasil cetak tetap memakai ukuran mm aslinya. */}
                <p className="mb-3 text-xs text-slate-500">Preview:</p>
                <div
                    ref={previewBoxRef}
                    className="overflow-x-hidden overflow-y-auto"
                    style={{
                        maxHeight: 480,
                        height: previewHeight ?? undefined,
                    }}
                >
                    <div
                        style={{
                            transform: `scale(${previewScale})`,
                            transformOrigin: "top left",
                            width: "max-content",
                        }}
                    >
                        <div ref={printRef}>
                            <BarcodeLabelGrid
                                products={productsToPrint}
                                size={size}
                                showPrice={showPrice}
                                showOngkir={showOngkir}
                                ongkirAmount={ongkirAmount}
                                copies={copies}
                            />
                        </div>
                    </div>
                </div>
            </div>
        </Modal>
    );
}