import { useRef, useState } from "react";
import Button from "@/Components/UI/Button";
import { IconArmchair, IconPencilCog, IconQrcode } from "@tabler/icons-react";
import { formatCurrency } from "@/Utils/format";

const GRID_SIZE = 40;
// Jarak gerak minimum (px layar) sebelum sebuah tekan dianggap seret,
// bukan klik untuk memilih meja.
const DRAG_THRESHOLD_PX = 4;

/**
 * Ubah posisi kursor (clientX/clientY) menjadi sel grid denah.
 * Memakai matriks transformasi SVG bila tersedia supaya tetap benar
 * meski viewBox di-letterbox (mis. tinggi minimum 500px), dengan
 * fallback ke perhitungan rect untuk jsdom/browser lama.
 */
export function clientToGridCell(svg, clientX, clientY, gridWidth, gridHeight) {
    const clamp = (value, max) => Math.max(0, Math.min(max - 1, value));
    const screenCtm = typeof svg.getScreenCTM === "function" ? svg.getScreenCTM() : null;

    if (screenCtm && typeof DOMPoint !== "undefined") {
        try {
            const point = new DOMPoint(clientX, clientY).matrixTransform(screenCtm.inverse());
            if (Number.isFinite(point.x) && Number.isFinite(point.y)) {
                return {
                    x: clamp(Math.floor(point.x / GRID_SIZE), gridWidth),
                    y: clamp(Math.floor(point.y / GRID_SIZE), gridHeight),
                };
            }
        } catch {
            // Matriks tidak bisa di-invers atau DOMPoint tidak lengkap:
            // lanjut ke fallback rect di bawah.
        }
    }

    const rect = svg.getBoundingClientRect();
    return {
        x: clamp(Math.floor((clientX - rect.left) / (rect.width / gridWidth)), gridWidth),
        y: clamp(Math.floor((clientY - rect.top) / (rect.height / gridHeight)), gridHeight),
    };
}

function TableShape({ table, onPointerDown, onPointerMove, onPointerUp, isSelected, isDragging, dragOffset, onClick, isClickSuppressed }) {
    const { shape, name, is_active, occupancy } = table;
    const occupied = Boolean(occupancy);
    const colorClass = !is_active
        ? "fill-slate-200 dark:fill-slate-700"
        : occupied
          ? "fill-warning-200 dark:fill-warning-800"
          : isSelected
            ? "fill-primary-500"
            : "fill-primary-200 dark:fill-primary-800";
    const textClass = is_active
        ? "text-slate-700 dark:text-slate-200"
        : "text-slate-400 dark:text-slate-500";

    // Seret memakai Pointer Events, bukan HTML5 drag-and-drop: drag HTML5
    // tidak jalan pada elemen SVG di Firefox, butuh dataTransfer.setData
    // (yang dulu tidak dipanggil), dan tidak berfungsi sama sekali di layar
    // sentuh. Pointer Events bekerja untuk mouse dan sentuh di semua browser.
    const pointerProps = onPointerDown
        ? {
            onPointerDown: (e) => onPointerDown(e, table),
            onPointerMove: (e) => onPointerMove?.(e, table),
            onPointerUp: (e) => onPointerUp?.(e, table),
            onPointerCancel: (e) => onPointerUp?.(e, table, true),
            style: { touchAction: "none" },
        }
        : {};

    return (
        <g
            {...pointerProps}
            role="button"
            tabIndex={0}
            aria-label={`${name}, ${is_active ? "aktif" : "nonaktif"}`}
            aria-pressed={isSelected}
            transform={isDragging && dragOffset ? `translate(${dragOffset.x} ${dragOffset.y})` : undefined}
            opacity={isDragging ? 0.7 : undefined}
            onClick={() => {
                if (isClickSuppressed?.()) return;
                onClick?.(table);
            }}
            onKeyDown={(event) => {
                if (event.key === "Enter" || event.key === " ") {
                    event.preventDefault();
                    onClick?.(table);
                }
            }}
            className="cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
        >
            {shape === "circle" ? (
                <circle
                    cx={table.pos_x * GRID_SIZE + GRID_SIZE / 2}
                    cy={table.pos_y * GRID_SIZE + GRID_SIZE / 2}
                    r={GRID_SIZE / 2 - 2}
                    className={`${colorClass} ${isSelected ? "stroke-primary-600 dark:stroke-primary-400" : "stroke-slate-300 dark:stroke-slate-600"} stroke-2 transition-colors`}
                />
            ) : (
                <rect
                    x={table.pos_x * GRID_SIZE + 1}
                    y={table.pos_y * GRID_SIZE + 1}
                    width={GRID_SIZE - 2}
                    height={GRID_SIZE - 2}
                    rx={4}
                    className={`${colorClass} ${isSelected ? "stroke-primary-600 dark:stroke-primary-400" : "stroke-slate-300 dark:stroke-slate-600"} stroke-2 transition-colors`}
                />
            )}
            <text
                x={table.pos_x * GRID_SIZE + GRID_SIZE / 2}
                y={table.pos_y * GRID_SIZE + GRID_SIZE / 2}
                textAnchor="middle"
                dominantBaseline="central"
                className={`${textClass} text-xs font-semibold pointer-events-none select-none`}
                fontSize={10}
            >
                {name}
            </text>
        </g>
    );
}

export default function FloorMap({
    tables,
    gridWidth,
    gridHeight,
    svgRef,
    canUpdate,
    canAccess,
    canProcessBills,
    selectedTable,
    onMoveTable,
    onSelect,
    onOpenTable,
    onDownloadQr,
    onEdit,
}) {
    const dragRef = useRef(null);
    const suppressClickRef = useRef(false);
    const [draggingId, setDraggingId] = useState(null);
    const [dragOffset, setDragOffset] = useState(null);

    const handlePointerDown = (e, table) => {
        if (!onMoveTable || (e.button !== undefined && e.button !== 0)) return;
        dragRef.current = {
            table,
            pointerId: e.pointerId,
            startX: e.clientX,
            startY: e.clientY,
            moved: false,
        };
        setDraggingId(table.id);
        setDragOffset({ x: 0, y: 0 });
        try {
            e.currentTarget.setPointerCapture?.(e.pointerId);
        } catch {
            // jsdom / browser lama tanpa pointer capture: gerakan tetap
            // dilacak lewat handler pada elemen yang sama.
        }
    };

    const handlePointerMove = (e, table) => {
        const drag = dragRef.current;
        if (!drag || drag.table.id !== table.id || (e.pointerId !== undefined && e.pointerId !== drag.pointerId)) return;
        const dx = e.clientX - drag.startX;
        const dy = e.clientY - drag.startY;
        if (!drag.moved && Math.hypot(dx, dy) <= DRAG_THRESHOLD_PX) return;
        drag.moved = true;
        const svg = svgRef.current;
        if (!svg) return;
        const rect = svg.getBoundingClientRect();
        const scaleX = rect.width ? (gridWidth * GRID_SIZE) / rect.width : 1;
        const scaleY = rect.height ? (gridHeight * GRID_SIZE) / rect.height : 1;
        setDragOffset({ x: dx * scaleX, y: dy * scaleY });
    };

    const finishDrag = (e, table, cancelled = false) => {
        const drag = dragRef.current;
        if (!drag || drag.table.id !== table.id) return;
        dragRef.current = null;
        setDraggingId(null);
        setDragOffset(null);
        if (cancelled || !drag.moved) return;
        const svg = svgRef.current;
        if (!svg || !onMoveTable) return;
        const cell = clientToGridCell(svg, e.clientX, e.clientY, gridWidth, gridHeight);
        // Klik yang menyusul pointerup setelah seret harus diabaikan supaya
        // meja yang dilewati saat seret tidak malah terpilih.
        suppressClickRef.current = true;
        setTimeout(() => {
            suppressClickRef.current = false;
        }, 0);
        onMoveTable(table, cell.x, cell.y);
    };

    return (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-3 sm:p-4 overflow-x-auto">
            <svg
                ref={svgRef}
                viewBox={`0 0 ${gridWidth * GRID_SIZE} ${gridHeight * GRID_SIZE}`}
                className="w-full min-h-[500px] bg-slate-50 dark:bg-slate-800 rounded-xl"
            >
                {Array.from({ length: gridWidth }, (_, col) =>
                    Array.from({ length: gridHeight }, (_, row) => (
                        <rect
                            key={`${col}-${row}`}
                            x={col * GRID_SIZE}
                            y={row * GRID_SIZE}
                            width={GRID_SIZE}
                            height={GRID_SIZE}
                            className="fill-transparent stroke-slate-200 dark:stroke-slate-700"
                            strokeWidth={0.5}
                        />
                    ))
                )}
                {tables.map((table) => (
                    <TableShape
                        key={table.id}
                        table={table}
                        onPointerDown={canUpdate ? handlePointerDown : null}
                        onPointerMove={canUpdate ? handlePointerMove : null}
                        onPointerUp={canUpdate ? finishDrag : null}
                        isSelected={selectedTable?.id === table.id}
                        isDragging={draggingId === table.id}
                        dragOffset={draggingId === table.id ? dragOffset : null}
                        onClick={onSelect}
                        isClickSuppressed={() => suppressClickRef.current}
                    />
                ))}
            </svg>
            {selectedTable && (
                <div className="mt-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-xl border border-slate-200 dark:border-slate-700 p-3" aria-live="polite">
                    <div>
                        <p className="font-medium text-slate-800 dark:text-slate-200">{selectedTable.name}</p>
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {selectedTable.area?.name ?? "Tanpa area"} · {selectedTable.capacity} orang ·{" "}
                            {selectedTable.occupancy
                                ? `Terisi · ${selectedTable.occupancy.guest_count ?? "-"} tamu · ${formatCurrency(selectedTable.occupancy.running_total)}`
                                : selectedTable.is_active
                                  ? "Tersedia"
                                  : "Nonaktif"}
                        </p>
                    </div>
                    <div className="flex gap-2">
                        {canProcessBills && !selectedTable.occupancy && selectedTable.is_active && (
                            <Button
                                variant="secondary"
                                onClick={() => onOpenTable(selectedTable)}
                                className="min-h-11 border-success-200 bg-success-100 text-success-700 dark:border-success-800 dark:bg-success-900/50 dark:text-success-300"
                            >
                                <IconArmchair size={16} />
                                Buka Meja
                            </Button>
                        )}
                        {canAccess && (
                            <Button
                                variant="secondary"
                                onClick={() => onDownloadQr(selectedTable)}
                                className="min-h-11 bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                            >
                                <IconQrcode size={16} />
                                QR Meja
                            </Button>
                        )}
                        {canUpdate && (
                            <Button
                                variant="secondary"
                                onClick={() => onEdit(selectedTable)}
                                className="min-h-11 border-warning-200 bg-warning-100 text-warning-700 dark:border-warning-800 dark:bg-warning-900/50 dark:text-warning-300"
                            >
                                <IconPencilCog size={16} />
                                Edit
                            </Button>
                        )}
                    </div>
                </div>
            )}
            {canUpdate && <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">Pilih meja untuk melihat aksi. Seret meja untuk memindahkan atau atur posisi melalui Edit.</p>}
        </div>
    );
}
