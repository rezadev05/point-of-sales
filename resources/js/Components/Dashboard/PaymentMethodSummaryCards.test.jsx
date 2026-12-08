// @vitest-environment jsdom
import { render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import PaymentMethodSummaryCards, {
    PAYMENT_METHOD_COLORS,
} from "./PaymentMethodSummaryCards";

const chartConfigs = [];

vi.mock("@/Utils/charts", () => ({
    loadChart: vi.fn(async () =>
        class FakeChart {
            constructor(canvas, config) {
                chartConfigs.push(config);
            }

            destroy() {}
        },
    ),
}));

const data = [
    { method: "cash", label: "Tunai", total: 115000, percentage: 46 },
    {
        method: "bank_transfer",
        label: "Transfer Bank",
        total: 50000,
        percentage: 20,
    },
    { method: "qris", label: "QRIS", total: 55000, percentage: 22 },
    { method: "xendit", label: "Xendit", total: 20000, percentage: 8 },
    { method: "midtrans", label: "Midtrans", total: 10000, percentage: 4 },
];

describe("PaymentMethodSummaryCards", () => {
    it("renders doughnut chart and detail card with amounts and percentages", async () => {
        chartConfigs.length = 0;
        render(<PaymentMethodSummaryCards data={data} />);

        expect(screen.getByText("Grafik Metode Pembayaran")).toBeTruthy();
        expect(screen.getByText("Rincian Dana Masuk")).toBeTruthy();

        for (const row of data) {
            expect(screen.getByText(row.label)).toBeTruthy();
            expect(screen.getByText(`${row.percentage}%`)).toBeTruthy();
        }
        expect(screen.getByText(/115\.000/)).toBeTruthy();
        expect(screen.getByText(/250\.000/)).toBeTruthy();

        await waitFor(() => expect(chartConfigs).toHaveLength(1));
        const config = chartConfigs[0];
        expect(config.type).toBe("doughnut");
        expect(config.data.labels).toEqual([
            "Tunai",
            "Transfer Bank",
            "QRIS",
            "Xendit",
            "Midtrans",
        ]);
        expect(config.data.datasets[0].data).toEqual([
            115000, 50000, 55000, 20000, 10000,
        ]);
        expect(config.data.datasets[0].backgroundColor).toEqual([
            PAYMENT_METHOD_COLORS.cash,
            PAYMENT_METHOD_COLORS.bank_transfer,
            PAYMENT_METHOD_COLORS.qris,
            PAYMENT_METHOD_COLORS.xendit,
            PAYMENT_METHOD_COLORS.midtrans,
        ]);
    });

    it("shows empty state when there is no incoming money yet", () => {
        chartConfigs.length = 0;
        render(
            <PaymentMethodSummaryCards
                data={data.map((row) => ({
                    ...row,
                    total: 0,
                    percentage: 0,
                }))}
            />,
        );

        expect(screen.getByText("Belum ada dana masuk")).toBeTruthy();
        expect(screen.getAllByText("0%")).toHaveLength(5);
    });
});
