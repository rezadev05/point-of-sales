import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router } from "@inertiajs/react";
import Badge from "@/Components/UI/Badge";
import PageHeader from "@/Components/UI/PageHeader";
import Select from "@/Components/UI/Select";
import Table from "@/Components/UI/Table";
import { formatDate, formatTime } from "@/Utils/format";

const TYPE_LABELS = {
    automatic: "Otomatis",
    manual: "Manual",
};

export default function WhatsappLogs({ logs, filters }) {
    const applyFilter = (key, value) => {
        router.get(
            route("settings.whatsapp.logs"),
            { ...filters, [key]: value },
            { preserveScroll: true, preserveState: true }
        );
    };

    return (
        <>
            <Head title="Log Pengiriman Struk WhatsApp" />
            <div className="space-y-6">
                <PageHeader
                    title="Log Pengiriman Struk WhatsApp"
                    description="Riwayat kirim struk 58mm ke WhatsApp pelanggan, otomatis maupun manual, beserta respons service."
                />

                <div>
                    <Link
                        href={route("settings.whatsapp")}
                        className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm font-medium text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
                    >
                        Kembali ke Pengaturan WhatsApp
                    </Link>
                </div>

                <div className="flex flex-wrap gap-3">
                    <Select
                        aria-label="Filter status pengiriman"
                        value={filters?.status || ""}
                        onChange={(e) => applyFilter("status", e.target.value)}
                        className="h-11"
                    >
                        <option value="">Semua status</option>
                        <option value="success">Sukses</option>
                        <option value="failed">Gagal</option>
                    </Select>
                    <Select
                        aria-label="Filter jenis pengiriman"
                        value={filters?.type || ""}
                        onChange={(e) => applyFilter("type", e.target.value)}
                        className="h-11"
                    >
                        <option value="">Semua jenis</option>
                        <option value="automatic">Otomatis</option>
                        <option value="manual">Manual</option>
                    </Select>
                </div>

                <Table.Card>
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>Waktu</Table.Th>
                                <Table.Th>Transaksi</Table.Th>
                                <Table.Th>Pelanggan</Table.Th>
                                <Table.Th>Nomor Tujuan</Table.Th>
                                <Table.Th>Jenis</Table.Th>
                                <Table.Th>Status</Table.Th>
                                <Table.Th>Respons Service</Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {logs.data.length === 0 && (
                                <Table.Empty
                                    colSpan={7}
                                    message="Belum ada pengiriman struk WhatsApp tercatat."
                                />
                            )}
                            {logs.data.map((log) => (
                                <Table.Tr key={log.id} className="align-top">
                                    <Table.Td>
                                        {formatDate(log.created_at, { day: "2-digit", month: "2-digit", year: "numeric" })}{" "}
                                        {formatTime(log.created_at)}
                                    </Table.Td>
                                    <Table.Td className="font-medium text-slate-800 dark:text-white">
                                        {log.transaction?.invoice || "-"}
                                    </Table.Td>
                                    <Table.Td>{log.customer?.name || "-"}</Table.Td>
                                    <Table.Td>{log.target_phone || "-"}</Table.Td>
                                    <Table.Td>
                                        <Badge tone={log.type === "automatic" ? "primary" : "slate"}>
                                            {TYPE_LABELS[log.type] || log.type}
                                        </Badge>
                                    </Table.Td>
                                    <Table.Td>
                                        <Badge tone={log.status === "success" ? "success" : "danger"}>
                                            {log.status === "success" ? "Sukses" : "Gagal"}
                                        </Badge>
                                    </Table.Td>
                                    <Table.Td className="whitespace-normal">
                                        {log.response || "-"}
                                    </Table.Td>
                                </Table.Tr>
                            ))}
                        </Table.Tbody>
                    </Table>
                </Table.Card>

                {logs.links?.length > 3 && (
                    <div className="flex flex-wrap gap-2">
                        {logs.links.map((link, index) => (
                            <Link
                                key={index}
                                href={link.url || "#"}
                                preserveScroll
                                className={`px-3 py-1.5 rounded-lg text-sm border ${
                                    link.active
                                        ? "bg-primary-500 text-white border-primary-500"
                                        : "bg-white dark:bg-slate-900 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700"
                                } ${!link.url ? "opacity-40 pointer-events-none" : ""}`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

WhatsappLogs.layout = (page) => <DashboardLayout children={page} />;
