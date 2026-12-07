// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import FloorMap, { clientToGridCell } from '../Components/DineIn/FloorMap';

// jsdom tidak punya konstruktor PointerEvent: fireEvent.pointer* membuat
// Event biasa tanpa clientX/clientY. Polyfill minimal supaya koordinat
// seret bisa diuji (browser asli selalu mengirimkannya).
if (typeof globalThis.PointerEvent === 'undefined') {
    globalThis.PointerEvent = class PointerEvent extends MouseEvent {
        constructor(type, init = {}) {
            super(type, init);
            this.pointerId = init.pointerId ?? 0;
            this.pointerType = init.pointerType ?? 'mouse';
            this.isPrimary = init.isPrimary ?? true;
        }
    };
}

const tables = [
    { id: 1, name: 'M1', shape: 'square', pos_x: 0, pos_y: 0, capacity: 4, is_active: true, area: { name: 'Dalam' } },
    { id: 2, name: 'M2', shape: 'circle', pos_x: 5, pos_y: 5, capacity: 2, is_active: true, area: { name: 'Dalam' } },
];

const baseProps = {
    tables,
    gridWidth: 25,
    gridHeight: 15,
    canUpdate: true,
    canAccess: true,
    canProcessBills: false,
    selectedTable: null,
    onMoveTable: vi.fn(),
    onSelect: vi.fn(),
    onOpenTable: vi.fn(),
    onDownloadQr: vi.fn(),
    onEdit: vi.fn(),
};

function renderMap(props = {}) {
    const svgRef = { current: null };
    const utils = render(<FloorMap {...baseProps} {...props} svgRef={svgRef} />);
    const svg = utils.container.querySelector('svg');
    // jsdom tidak punya layout: tetapkan ukuran denah 1000x600 (sel 40px).
    svg.getBoundingClientRect = () => ({
        left: 0, top: 0, width: 1000, height: 600,
        right: 1000, bottom: 600, x: 0, y: 0, toJSON: () => ({}),
    });
    return { ...utils, svg };
}

describe('FloorMap seret meja (Pointer Events)', () => {
    it('menyeret meja ke sel lain dan memanggil onMoveTable dengan sel di bawah kursor', () => {
        const onMoveTable = vi.fn();
        const onSelect = vi.fn();
        renderMap({ onMoveTable, onSelect });
        const shape = screen.getByRole('button', { name: /M1, aktif/i });

        fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.pointerMove(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });
        fireEvent.pointerUp(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });

        // Sel di bawah kursor: floor(220/40)=5, floor(140/40)=3.
        expect(onMoveTable).toHaveBeenCalledTimes(1);
        expect(onMoveTable).toHaveBeenCalledWith(tables[0], 5, 3);
        // Klik yang menyusul seret tidak boleh memilih meja lain.
        fireEvent.click(shape);
        expect(onSelect).not.toHaveBeenCalled();
    });

    it('klik tanpa gerak memilih meja dan tidak memindahkan', () => {
        const onMoveTable = vi.fn();
        const onSelect = vi.fn();
        renderMap({ onMoveTable, onSelect });
        const shape = screen.getByRole('button', { name: /M1, aktif/i });

        fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.pointerUp(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.click(shape);

        expect(onMoveTable).not.toHaveBeenCalled();
        expect(onSelect).toHaveBeenCalledWith(tables[0]);
    });

    it('seret melewati tepi denah dijepit ke sel terakhir', () => {
        const onMoveTable = vi.fn();
        renderMap({ onMoveTable });
        const shape = screen.getByRole('button', { name: /M1, aktif/i });

        fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.pointerMove(shape, { clientX: 2000, clientY: 2000, button: 0, pointerId: 1 });
        fireEvent.pointerUp(shape, { clientX: 2000, clientY: 2000, button: 0, pointerId: 1 });

        expect(onMoveTable).toHaveBeenCalledWith(tables[0], 24, 14);
    });

    it('seret yang dibatalkan tidak memindahkan meja', () => {
        const onMoveTable = vi.fn();
        renderMap({ onMoveTable });
        const shape = screen.getByRole('button', { name: /M1, aktif/i });

        fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.pointerMove(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });
        fireEvent.pointerCancel(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });

        expect(onMoveTable).not.toHaveBeenCalled();
    });

    it('tanpa izin ubah, meja tidak bisa diseret', () => {
        const onMoveTable = vi.fn();
        renderMap({ onMoveTable, canUpdate: false });
        const shape = screen.getByRole('button', { name: /M1, aktif/i });

        fireEvent.pointerDown(shape, { clientX: 20, clientY: 20, button: 0, pointerId: 1 });
        fireEvent.pointerMove(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });
        fireEvent.pointerUp(shape, { clientX: 220, clientY: 140, button: 0, pointerId: 1 });

        expect(onMoveTable).not.toHaveBeenCalled();
    });
});

describe('clientToGridCell', () => {
    it('memakai rect saat getScreenCTM tidak tersedia (jsdom)', () => {
        const svg = {
            getBoundingClientRect: () => ({ left: 100, top: 50, width: 1000, height: 600 }),
        };
        expect(clientToGridCell(svg, 320, 190, 25, 15)).toEqual({ x: 5, y: 3 });
        expect(clientToGridCell(svg, 5000, 5000, 25, 15)).toEqual({ x: 24, y: 14 });
        expect(clientToGridCell(svg, -50, -50, 25, 15)).toEqual({ x: 0, y: 0 });
    });

    it('memakai matriks transformasi SVG bila tersedia (browser)', () => {
        const RealDOMPoint = globalThis.DOMPoint;
        globalThis.DOMPoint = class {
            constructor(x, y) { this.x = x; this.y = y; }
            matrixTransform(m) { return { x: this.x + m.e, y: this.y + m.f }; }
        };
        try {
            const svg = {
                getScreenCTM: () => ({ inverse: () => ({ e: -40, f: -80 }) }),
                getBoundingClientRect: () => ({ left: 0, top: 0, width: 1000, height: 600 }),
            };
            // Titik layar (220,140) -> titik SVG (180,60) -> sel (4,1).
            expect(clientToGridCell(svg, 220, 140, 25, 15)).toEqual({ x: 4, y: 1 });
        } finally {
            if (RealDOMPoint === undefined) delete globalThis.DOMPoint;
            else globalThis.DOMPoint = RealDOMPoint;
        }
    });
});
