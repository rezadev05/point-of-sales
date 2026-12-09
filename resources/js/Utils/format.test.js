import { describe, expect, it } from "vitest";
import {
    formatConversionFactor,
    parseConversionFactor,
    formatCurrency,
    formatDate,
    formatDateTime,
    formatLongDate,
    formatNumber,
    formatPartialDate,
    formatTime,
} from "./format";

describe("format utilities", () => {
    it("formats currency as rupiah without decimals", () => {
        expect(formatCurrency(150000)).toContain("150.000");
        expect(formatCurrency(null)).toContain("0");
    });

    it("formats numbers with Indonesian separators", () => {
        expect(formatNumber(1234567)).toBe("1.234.567");
        expect(formatNumber(12.345, { maximumFractionDigits: 2 })).toBe("12,35");
    });

    it("formats conversion factors without trailing zeros", () => {
        expect(formatConversionFactor("1.0000")).toBe("1");
        expect(formatConversionFactor(1)).toBe("1");
        expect(formatConversionFactor("1.5000")).toBe("1,5");
        expect(formatConversionFactor("0.2500")).toBe("0,25");
        expect(formatConversionFactor("12.0000")).toBe("12");
        expect(formatConversionFactor(1500)).toBe("1.500");
        expect(formatConversionFactor("")).toBe("");
        expect(formatConversionFactor(null)).toBe("");
    });

    it("parses conversion factor input with comma or dot decimals", () => {
        expect(parseConversionFactor("1")).toBe(1);
        expect(parseConversionFactor("1,5")).toBe(1.5);
        expect(parseConversionFactor("1.5")).toBe(1.5);
        expect(parseConversionFactor("0,25")).toBe(0.25);
        expect(parseConversionFactor("1.500")).toBe(1500);
        expect(parseConversionFactor("1.500,25")).toBe(1500.25);
        expect(parseConversionFactor(2)).toBe(2);
        expect(parseConversionFactor("")).toBe("");
        // Tidak terbaca diteruskan apa adanya agar validasi server menolak.
        expect(parseConversionFactor("abc")).toBe("abc");
        // Bolak-balik tampil -> simpan tidak mengubah nilai.
        expect(parseConversionFactor(formatConversionFactor("1.0000"))).toBe(1);
        expect(parseConversionFactor(formatConversionFactor("1.5000"))).toBe(
            1.5
        );
    });

    it("formats dates and returns a dash for empty values", () => {
        expect(formatDate("2026-11-29")).toBe("29 Nov 2026");
        expect(formatDate(null)).toBe("-");
        expect(formatDate("not-a-date")).toBe("-");
    });

    it("formats date time and time", () => {
        expect(formatDateTime("2026-11-29T14:30:00")).toContain("2026");
        expect(formatTime("2026-11-29T14:30:00")).toMatch(/14[.:]30/);
    });

    it("supports dateStyle without conflicting date components", () => {
        expect(formatDate("2026-11-29", { dateStyle: "medium" })).toContain(
            "2026"
        );
        expect(
            formatDateTime("2026-11-29T14:30:00", {
                dateStyle: "medium",
                timeStyle: "short",
            })
        ).toContain("2026");
    });

    it("supports explicit components without conflicting style options", () => {
        expect(
            formatDateTime("2026-11-29T14:30:00", {
                year: "numeric",
                month: "long",
                day: "numeric",
            })
        ).toContain("2026");
        expect(formatTime("2026-11-29T14:30:00", { hour: "2-digit" })).toMatch(
            /14/
        );
    });

    it("formats partial release dates in Indonesian and English", () => {
        expect(formatPartialDate("2026", "id")).toBe("2026");
        expect(formatPartialDate("2026-08", "id")).toBe("Agu 2026");
        expect(formatPartialDate("2026-08", "en")).toBe("Aug 2026");
        expect(formatPartialDate("2026-11-29", "id")).toBe("29 Nov 2026");
        expect(formatPartialDate("2026-11-29", "en")).toBe("Nov 29, 2026");
    });

    it("formats long dates and falls back to partial dates", () => {
        expect(formatLongDate("2026-11-29", "id")).toBe("29 November 2026");
        expect(formatLongDate("2026-11-29", "en")).toBe("November 29, 2026");
        expect(formatLongDate("2026-08", "id")).toBe("Agu 2026");
    });
});
