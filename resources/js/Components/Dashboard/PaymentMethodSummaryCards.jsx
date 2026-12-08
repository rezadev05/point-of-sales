import { useEffect, useMemo, useRef } from "react";
import { IconChartDonut, IconWallet } from "@tabler/icons-react";
import Card from "@/Components/UI/Card";
import { loadChart } from "@/Utils/charts";
import { formatCurrency, formatPercentage } from "@/Utils/format";

export const PAYMENT_METHOD_COLORS = {
    cash: "#10b981",
    bank_transfer: "#3b82f6",
    qris: "#8b5cf6",
    xendit: "#f59e0b",
    midtrans: "#f43f5e",
};

/**
 * Grafik bulat (donut) + card rincian dana masuk per metode pembayaran.
 * Data dari PaymentMethodSummaryQuery: selalu lima metode
 * (Tunai, Transfer Bank, QRIS, Xendit, Midtrans) dengan nominal neto
 * dan persentase dari total kelima metode.
 */
export default function PaymentMethodSummaryCards({ data = [] }) {
    const rows = useMemo(() => data ?? [], [data]);
    const total = useMemo(
        () => rows.reduce((sum, row) => sum + Number(row.total ?? 0), 0),
        [rows],
    );
    const canvasRef = useRef(null);
    const chartInstance = useRef(null);

    useEffect(() => {
        let cancelled = false;

        if (chartInstance.current) {
            chartInstance.current.destroy();
            chartInstance.current = null;
        }

        if (!canvasRef.current || total <= 0) return;

        const canvas = canvasRef.current;
        const init = async () => {
            const Chart = await loadChart();
            if (cancelled) return;

            chartInstance.current = new Chart(canvas, {
                type: "doughnut",
                data: {
                    labels: rows.map((row) => row.label),
                    datasets: [
                        {
                            data: rows.map((row) => Number(row.total ?? 0)),
                            backgroundColor: rows.map(
                                (row) =>
                                    PAYMENT_METHOD_COLORS[row.method] ??
                                    "#94a3b8",
                            ),
                            borderWidth: 2,
                            borderColor: "rgba(255, 255, 255, 0.9)",
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: "62%",
                    plugins: {
                        legend: {
                            position: "bottom",
                            labels: {
                                color: "#94a3b8",
                                font: { size: 11 },
                                boxWidth: 12,
                                padding: 12,
                            },
                        },
                        tooltip: {
                            backgroundColor: "#1e293b",
                            titleColor: "#f1f5f9",
                            bodyColor: "#f1f5f9",
                            padding: 12,
                            borderRadius: 8,
                            callbacks: {
                                label: (ctx) => {
                                    const row = rows[ctx.dataIndex];
                                    return ` ${formatCurrency(ctx.raw)} (${formatPercentage(row?.percentage ?? 0)}%)`;
                                },
                            },
                        },
                    },
                },
            });
        };

        init();

        return () => {
            cancelled = true;
            chartInstance.current?.destroy();
            chartInstance.current = null;
        };
    }, [rows, total]);

    return (
        <>
            <Card
                title="Grafik Metode Pembayaran"
                description="Dana masuk per metode"
                icon={<IconChartDonut size={18} />}
            >
                {total > 0 ? (
                    <div className="h-64">
                        <canvas
                            ref={canvasRef}
                            aria-label="Grafik bulat metode pembayaran"
                        />
                    </div>
                ) : (
                    <div className="flex h-64 items-center justify-center text-sm text-slate-400 dark:text-slate-500">
                        Belum ada dana masuk
                    </div>
                )}
            </Card>

            <Card
                title="Rincian Dana Masuk"
                description="Per metode pembayaran"
                icon={<IconWallet size={18} />}
            >
                <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                    {rows.map((row) => (
                        <li
                            key={row.method}
                            className="flex items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                        >
                            <div className="flex items-center gap-3">
                                <span
                                    className="h-3 w-3 shrink-0 rounded-full"
                                    style={{
                                        backgroundColor:
                                            PAYMENT_METHOD_COLORS[row.method] ??
                                            "#94a3b8",
                                    }}
                                />
                                <span className="text-sm text-slate-700 dark:text-slate-300">
                                    {row.label}
                                </span>
                            </div>
                            <div className="text-right">
                                <p className="text-sm font-semibold text-slate-800 dark:text-slate-200">
                                    {formatCurrency(row.total)}
                                </p>
                                <p className="text-xs text-slate-500 dark:text-slate-400">
                                    {formatPercentage(row.percentage)}%
                                </p>
                            </div>
                        </li>
                    ))}
                </ul>
                <div className="mt-3 flex items-center justify-between border-t border-slate-200 pt-3 dark:border-slate-800">
                    <span className="text-sm font-semibold text-slate-800 dark:text-slate-200">
                        Total
                    </span>
                    <span className="text-sm font-bold text-primary-600 dark:text-primary-400">
                        {formatCurrency(total)}
                    </span>
                </div>
            </Card>
        </>
    );
}
