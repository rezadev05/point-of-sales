import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

if (!globalThis.ResizeObserver) {
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
}

// jsdom tidak punya canvas 2d: JsBarcode mengukur lebar teks nilai lewat
// canvas. Stub minimal supaya barcode benar-benar tergambar di tes.
if (typeof HTMLCanvasElement !== 'undefined') {
    HTMLCanvasElement.prototype.getContext = function () {
        return {
            font: '',
            measureText: (text) => ({ width: String(text).length * 7 }),
        };
    };
}

afterEach(() => {
    cleanup();
});