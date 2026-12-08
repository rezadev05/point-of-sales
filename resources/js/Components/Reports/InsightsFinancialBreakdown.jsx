import Card from "@/Components/UI/Card";
import { formatCurrency } from "@/Utils/format";
import { IconReportMoney } from "@tabler/icons-react";

/**
 * Rincian keuangan seluruh komponen transaksi Insights, mengikuti
 * filter aktif yang sama. Baris utama selalu tampil (termasuk nol)
 * agar strukturnya konsisten; kolom kustom tampil per nama kolom
 * dari snapshot transaksi. PPN inclusive hanya keterangan karena
 * sudah termasuk subtotal produk, tidak ditambah lagi.
 */
export default function InsightsFinancialBreakdown({ data }) {
    if (!data) return null;

    const rows = [
        { label: "Subtotal Produk", amount: data.product_subtotal },
        { label: "Promo", amount: -Number(data.promo_discount_total || 0), negative: true },
        {
            label: "Subtotal Setelah Promo",
            amount: data.subtotal_after_promo,
            strong: true,
        },
        { label: "Diskon Manual", amount: -Number(data.manual_discount_total || 0), negative: true },
        { label: "Voucher", amount: -Number(data.voucher_discount_total || 0), negative: true },
        { label: "Redeem Poin", amount: -Number(data.loyalty_discount_total || 0), negative: true },
        ...(data.custom_reducing || []).map((field) => ({
            label: field.name,
            amount: -Number(field.amount || 0),
            negative: true,
        })),
        { label: "Ongkir", amount: data.shipping_cost, positive: true },
        {
            label: "PPN (ditambah ke total)",
            amount: data.tax_exclusive_total,
            positive: true,
        },
        ...(data.custom_additive || []).map((field) => ({
            label: field.name,
            amount: Number(field.amount || 0),
            positive: true,
        })),
        { label: "Grand Total", amount: data.grand_total, strong: true, total: true },
    ];

    const summaryRows = [
        ...(Number(data.tax_inclusive_total || 0) > 0
            ? [
                  {
                      label: "Termasuk PPN (sudah di harga produk)",
                      amount: data.tax_inclusive_total,
                  },
              ]
            : []),
        {
            label: "Retur Selesai",
            amount: -Number(data.completed_returns_total || 0),
            negative: true,
        },
        { label: "Pendapatan Bersih", amount: data.net_revenue_total, strong: true },
        { label: "Profit", amount: data.profit_total, strong: true },
    ];

    const renderRow = (row, index) => (
        <div
            key={`${row.label}-${index}`}
            className={`flex items-center justify-between gap-4 py-1.5 text-sm ${
                row.total
                    ? "mt-1 border-t border-slate-200 pt-2 dark:border-slate-700"
                    : ""
            }`}
        >
            <span
                className={
                    row.strong
                        ? "font-semibold text-slate-800 dark:text-white"
                        : "text-slate-500 dark:text-slate-400"
                }
            >
                {row.label}
            </span>
            <span
                className={
                    row.strong
                        ? "font-bold text-slate-900 dark:text-white"
                        : row.negative && Number(row.amount) < 0
                          ? "font-medium text-rose-600 dark:text-rose-400"
                          : "font-medium text-slate-700 dark:text-slate-200"
                }
            >
                {row.positive && Number(row.amount) > 0 ? "+" : ""}
                {formatCurrency(Number(row.amount || 0))}
            </span>
        </div>
    );

    return (
        <Card
            title="Rincian Keuangan"
            description="Seluruh komponen keuangan mengikuti filter aktif"
            icon={<IconReportMoney size={18} />}
        >
            <div className="grid gap-x-10 lg:grid-cols-2">
                <div>{rows.map(renderRow)}</div>
                <div className="mt-2 lg:mt-0">{summaryRows.map(renderRow)}</div>
            </div>
        </Card>
    );
}
