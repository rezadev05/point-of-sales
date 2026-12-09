import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router } from "@inertiajs/react";
import Button, { IconButton, buttonStyles } from "@/Components/UI/Button";
import Table from "@/Components/UI/Table";
import PageHeader from "@/Components/UI/PageHeader";
import { IconArrowLeft, IconBrandWhatsapp, IconChecks, IconBan, IconPlayerPlay } from "@tabler/icons-react";
import toast from "react-hot-toast";
import { formatDateTime } from "@/Utils/format";

export default function Show({ campaign }) {
    const statusLabels = {
        pending: "Menunggu",
        ready_to_send: "Siap kirim",
        sent: "Terkirim",
        failed: "Gagal",
        skipped: "Dilewati",
    };
    const hasRetryableLogs = campaign.logs?.some((log) => ["failed", "ready_to_send"].includes(log.status));
    const hasFailedLogs = campaign.logs?.some((log) => log.status === "failed");

    const processCampaign = () => {
        router.post(route("crm-campaigns.process", campaign.id), {}, {
            preserveScroll: true,
            onSuccess: () => toast.success("Campaign diproses, cek Delivery Logs untuk hasil kirimnya"),
            onError: () => toast.error("Gagal memproses campaign"),
        });
    };

    const cancelCampaign = () => {
        router.post(route("crm-campaigns.cancel", campaign.id), {}, {
            preserveScroll: true,
            onSuccess: () => toast.success("Campaign dibatalkan"),
            onError: () => toast.error("Gagal membatalkan campaign"),
        });
    };

    return (
        <>
            <Head title={campaign.name} />
            <div className="mb-6">
                <Link href={route("crm-campaigns.index")} className="mb-3 inline-flex items-center gap-2 text-sm text-slate-500 hover:text-primary-600">
                    <IconArrowLeft size={16} />
                    Kembali ke CRM campaigns
                </Link>
                <PageHeader
                    title={campaign.name}
                    description={`${campaign.type} • status ${campaign.status} • diproses ${formatDateTime(campaign.processed_at, { dateStyle: "medium", timeStyle: "short" })}`}
                    actions={
                        <div className="flex gap-2">
                            {(campaign.status === "draft" || hasRetryableLogs) && campaign.status !== "cancelled" && (
                                <Button onClick={processCampaign}>
                                    <IconPlayerPlay size={16} />
                                    {campaign.status === "draft" ? "Proses Audience" : hasFailedLogs ? "Kirim Ulang yang Gagal" : "Kirim Pesan"}
                                </Button>
                            )}
                            {campaign.status !== "cancelled" && campaign.status !== "processed" && (
                                <Button variant="danger" onClick={cancelCampaign}>
                                    <IconBan size={18} aria-hidden="true" className="shrink-0" />
                                    Batalkan
                                </Button>
                            )}
                        </div>
                    }
                />
            </div>

            <div className="space-y-6">
                <div className="grid gap-6 lg:grid-cols-2">
                    <div className="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">Audience Snapshot</h2>
                        <div className="rounded-2xl bg-slate-50 p-4 dark:bg-slate-800/60">
                            <pre className="overflow-x-auto whitespace-pre-wrap break-words text-xs text-slate-600 dark:text-slate-300">
                                {JSON.stringify(campaign.audience_snapshot || [], null, 2)}
                            </pre>
                        </div>
                    </div>

                    <div className="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">Template Pesan</h2>
                        <p className="whitespace-pre-wrap break-words text-sm text-slate-600 dark:text-slate-300">
                            {campaign.message_template || "-"}
                        </p>
                    </div>
                </div>

                <Table.Card title="Delivery Logs">
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>Customer</Table.Th>
                                <Table.Th>Status</Table.Th>
                                <Table.Th>Payload</Table.Th>
                                <Table.Th align="center" className="w-36">Aksi</Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {campaign.logs.length > 0 ? (
                                campaign.logs.map((log) => (
                                    <Table.Tr key={log.id}>
                                        <Table.Td>
                                            <Link href={log.customer ? route("customers.show", log.customer.id) : "#"} className="font-semibold text-slate-800 hover:text-primary-600 dark:text-slate-100">
                                                {log.customer?.name || "Tanpa customer"}
                                            </Link>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">{log.customer?.no_telp || "-"}</p>
                                        </Table.Td>
                                        <Table.Td>
                                            <span className={log.status === "failed" ? "font-semibold text-danger-600 dark:text-danger-400" : log.status === "sent" ? "font-semibold text-success-600 dark:text-success-400" : ""}>
                                                {statusLabels[log.status] || log.status}
                                            </span>
                                        </Table.Td>
                                        <Table.Td>
                                            <p className="line-clamp-2 text-sm text-slate-600 dark:text-slate-300">{log.payload?.message || "-"}</p>
                                            {log.payload?.share_url && (
                                                <a
                                                    href={log.payload.share_url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="mt-1 inline-block text-xs font-semibold text-primary-600 hover:underline dark:text-primary-400"
                                                >
                                                    Buka Invoice
                                                </a>
                                            )}
                                            {log.status === "failed" && log.payload?.error && (
                                                <p className="mt-1 text-xs text-danger-600 dark:text-danger-400">{log.payload.error}</p>
                                            )}
                                        </Table.Td>
                                        <Table.Td align="center">
                                            <div className="flex items-center justify-center gap-2">
                                                {log.payload?.whatsapp_url && (
                                                    <a
                                                        href={log.payload.whatsapp_url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        aria-label="Buka WhatsApp"
                                                        className={buttonStyles({
                                                            size: "sm",
                                                            iconOnly: true,
                                                            variant: "secondary",
                                                            className:
                                                                "border-success-200 bg-success-50 text-success-600 hover:bg-success-100",
                                                        })}
                                                    >
                                                        <IconBrandWhatsapp size={16} />
                                                    </a>
                                                )}
                                                {log.status !== "sent" && (
                                                    <IconButton
                                                        label="Tandai terkirim"
                                                        variant="secondary"
                                                        onClick={() => router.post(route("crm-campaign-logs.mark-sent", log.id))}
                                                        className="border-primary-200 bg-primary-50 text-primary-600 hover:bg-primary-100"
                                                    >
                                                        <IconChecks size={16} />
                                                    </IconButton>
                                                )}
                                            </div>
                                        </Table.Td>
                                    </Table.Tr>
                                ))
                            ) : (
                                <Table.Empty colSpan={4} message="Belum ada delivery log untuk campaign ini." />
                            )}
                        </Table.Tbody>
                    </Table>
                </Table.Card>
            </div>
        </>
    );
}

Show.layout = (page) => <DashboardLayout children={page} />;
