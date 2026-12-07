// @vitest-environment jsdom
import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { downloadExport } from "./downloadExport";

vi.mock("react-hot-toast", () => ({
    default: {
        error: vi.fn(),
        success: vi.fn(),
    },
}));

import toast from "react-hot-toast";

function mockResponse({ ok = true, status = 200, disposition = null } = {}) {
    return {
        ok,
        status,
        headers: {
            get: (name) =>
                name === "Content-Disposition" ? disposition : null,
        },
        blob: async () => new Blob(["xlsx-bytes"], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" }),
    };
}

describe("downloadExport", () => {
    let clickSpy;
    let originalCreateObjectURL;
    let originalRevokeObjectURL;

    beforeEach(() => {
        vi.clearAllMocks();
        clickSpy = vi
            .spyOn(HTMLAnchorElement.prototype, "click")
            .mockImplementation(() => {});
        originalCreateObjectURL = URL.createObjectURL;
        originalRevokeObjectURL = URL.revokeObjectURL;
        URL.createObjectURL = vi.fn().mockReturnValue("blob:mock");
        URL.revokeObjectURL = vi.fn();
    });

    afterEach(() => {
        clickSpy.mockRestore();
        URL.createObjectURL = originalCreateObjectURL;
        URL.revokeObjectURL = originalRevokeObjectURL;
        vi.restoreAllMocks();
    });

    // Anchor dihapus lagi setelah diklik, jadi nama file dibaca dari
    // instance anchor yang menerima klik.
    const clickedAnchor = () => clickSpy.mock.instances[0];

    it("mengunduh file dengan nama dari header Content-Disposition", async () => {
        globalThis.fetch = vi.fn().mockResolvedValue(
            mockResponse({
                disposition:
                    'attachment; filename="laporan-penjualan-2026-05-01_sd_2026-05-02-20261207.xlsx"',
            })
        );

        const result = await downloadExport(
            "/dashboard/reports/sales/export?start_date=2026-05-01",
            "laporan-penjualan.xlsx"
        );

        expect(result).toBe(true);
        expect(globalThis.fetch).toHaveBeenCalledWith(
            "/dashboard/reports/sales/export?start_date=2026-05-01",
            expect.objectContaining({ credentials: "same-origin" })
        );
        expect(clickedAnchor().download).toBe(
            "laporan-penjualan-2026-05-01_sd_2026-05-02-20261207.xlsx"
        );
        expect(clickSpy).toHaveBeenCalled();
        expect(toast.error).not.toHaveBeenCalled();
    });

    it("memakai nama fallback bila server tidak mengirim Content-Disposition", async () => {
        globalThis.fetch = vi.fn().mockResolvedValue(mockResponse());

        const result = await downloadExport(
            "/dashboard/transactions/history/export",
            "riwayat-transaksi.xlsx"
        );

        expect(result).toBe(true);
        expect(clickedAnchor().download).toBe("riwayat-transaksi.xlsx");
    });

    it("menampilkan toast izin bila server menolak (403) dan tidak mengunduh", async () => {
        globalThis.fetch = vi
            .fn()
            .mockResolvedValue(mockResponse({ ok: false, status: 403 }));

        const result = await downloadExport(
            "/dashboard/reports/sales/export",
            "laporan-penjualan.xlsx"
        );

        expect(result).toBe(false);
        expect(toast.error).toHaveBeenCalledWith(
            expect.stringContaining("tidak punya izin")
        );
        expect(clickSpy).not.toHaveBeenCalled();
    });

    it("menampilkan toast gagal bila fetch melempar error jaringan", async () => {
        globalThis.fetch = vi.fn().mockRejectedValue(new Error("offline"));

        const result = await downloadExport(
            "/dashboard/reports/sales/export",
            "laporan-penjualan.xlsx"
        );

        expect(result).toBe(false);
        expect(toast.error).toHaveBeenCalled();
        expect(clickSpy).not.toHaveBeenCalled();
    });
});
