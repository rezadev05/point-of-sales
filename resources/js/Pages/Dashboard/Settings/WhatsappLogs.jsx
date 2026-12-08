import { useEffect, useState } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Head, Link, router } from "@inertiajs/react";
import Badge from "@/Components/UI/Badge";
import Button, { IconButton, buttonStyles } from "@/Components/UI/Button";
import DateInput from "@/Components/UI/DateInput";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import PageHeader from "@/Components/UI/PageHeader";
import Pagination from "@/Components/App/Pagination";
import Select from "@/Components/UI/Select";
import Table from "@/Components/UI/Table";
import { formatDate, formatTime } from "@/Utils/format";
import { IconArrowLeft, IconDatabaseOff, IconFilter, IconSearch, IconX } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

const TYPE_LABELS = {
    automatic: "Otomatis",
    manual: "Manual",
};

const defaultFilters = {
    search: "",
    status: "",
    type: "",
    start_date: "",
    end_date: "",
};

/**
 * Log pengiriman struk WhatsApp dengan UI dan sistem filter yang sama
 * seperti Riwayat Transaksi: tombol Filter (titik indikator bila ada
 * filter aktif), panel dropdown, draft filter, Cari untuk menerapkan,
 * X untuk reset.
 */
export default function WhatsappLogs({ logs, filters }) {
    const { t } = useTranslation();
    const [filterData, setFilterData] = useState({ ...defaultFilters, ...filters });
    const [showFilters, setShowFilters] = useState(false);

    useEffect(() => {
        setFilterData({ ...defaultFilters, ...filters });
    }, [filters]);

    const handleChange = (field, value) => {
        setFilterData((prev) => ({ ...prev, [field]: value }));
    };

    const applyFilters = (event) => {
        event.preventDefault();
        router.get(route("settings.whatsapp.logs"), filterData, {
            preserveScroll: true,
            preserveState: true,
        });
        setShowFilters(false);
    };

    const resetFilters = () => {
        setFilterData(defaultFilters);
        router.get(route("settings.whatsapp.logs"), defaultFilters, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];
    const currentPage = logs?.current_page ?? 1;
    const perPage = logs?.per_page ? Number(logs.per_page) : rows.length || 1;
    const hasActiveFilters =
        filterData.search ||
        filterData.status ||
        filterData.type ||
        filterData.start_date ||
        filterData.end_date;

    const renderStatus = (log) => (
        <Badge tone={log.status === "success" ? "success" : "danger"}>
            {log.status === "success" ? "Sukses" : "Gagal"}
        </Badge>
    );
    const renderType = (log) => (
        <Badge tone={log.type === "automatic" ? "primary" : "slate"}>
            {TYPE_LABELS[log.type] || log.type}
        </Badge>
    );
    const waktu = (log) =>
        `${formatDate(log.created_at, { day: "2-digit", month: "2-digit", year: "numeric" })} ${formatTime(log.created_at)}`;

    return (
        <>
            <Head title="Log Pengiriman Struk WhatsApp" />
            <div className="space-y-6">
                <PageHeader
                    title="Log Pengiriman Struk WhatsApp"
                    description={`${logs?.total || 0} pengiriman tercatat`}
                    actions={
                        <>
                            <Button
                                variant="secondary"
                                onClick={() => setShowFilters(!showFilters)}
                                className={
                                    showFilters || hasActiveFilters
                                        ? "border-primary-200 bg-primary-50 text-primary-700 dark:border-primary-800 dark:bg-primary-950/50 dark:text-primary-400"
                                        : ""
                                }
                            >
                                <IconFilter size={18} />
                                <span>Filter</span>
                                {hasActiveFilters && (
                                    <span className="w-2 h-2 rounded-full bg-primary-500"></span>
                                )}
                            </Button>
                            <Link
                                href={route("settings.whatsapp")}
                                className={buttonStyles({ variant: "secondary" })}
                            >
                                <IconArrowLeft size={18} />
                                <span>Pengaturan WhatsApp</span>
                            </Link>
                        </>
                    }
                />

                {showFilters && (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 animate-slide-up">
                        <form onSubmit={applyFilters}>
                            <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                <Field label="Pencarian">
                                    <Input
                                        type="text"
                                        placeholder="Invoice / nomor / pelanggan"
                                        value={filterData.search}
                                        onChange={(e) => handleChange("search", e.target.value)}
                                        className="h-11"
                                    />
                                </Field>
                                <Field label="Status">
                                    <Select
                                        aria-label="Filter status pengiriman"
                                        value={filterData.status}
                                        onChange={(e) => handleChange("status", e.target.value)}
                                        className="h-11"
                                    >
                                        <option value="">Semua status</option>
                                        <option value="success">Sukses</option>
                                        <option value="failed">Gagal</option>
                                    </Select>
                                </Field>
                                <Field label="Jenis">
                                    <Select
                                        aria-label="Filter jenis pengiriman"
                                        value={filterData.type}
                                        onChange={(e) => handleChange("type", e.target.value)}
                                        className="h-11"
                                    >
                                        <option value="">Semua jenis</option>
                                        <option value="automatic">Otomatis</option>
                                        <option value="manual">Manual</option>
                                    </Select>
                                </Field>
                                <Field label="Tanggal Mulai">
                                    <DateInput
                                        value={filterData.start_date}
                                        onChange={(e) => handleChange("start_date", e.target.value)}
                                        className="h-11"
                                    />
                                </Field>
                                <Field label="Tanggal Akhir">
                                    <DateInput
                                        value={filterData.end_date}
                                        onChange={(e) => handleChange("end_date", e.target.value)}
                                        className="h-11"
                                    />
                                </Field>
                                <div className="flex items-end gap-2">
                                    <Button type="submit" className="flex-1">
                                        <IconSearch size={18} />
                                        <span>{t("common.buttons.search")}</span>
                                    </Button>
                                    {hasActiveFilters && (
                                        <IconButton
                                            label="Reset filter"
                                            variant="secondary"
                                            onClick={resetFilters}
                                        >
                                            <IconX size={18} />
                                        </IconButton>
                                    )}
                                </div>
                            </div>
                        </form>
                    </div>
                )}

                {rows.length > 0 ? (
                    <>
                        <Table.Card title="Log Pengiriman Struk WhatsApp" className="hidden sm:block">
                            <Table>
                                <Table.Thead>
                                    <Table.Tr>
                                        <Table.Th>No</Table.Th>
                                        <Table.Th>Waktu</Table.Th>
                                        <Table.Th>Transaksi</Table.Th>
                                        <Table.Th>Pelanggan</Table.Th>
                                        <Table.Th>Nomor Tujuan</Table.Th>
                                        <Table.Th align="center">Jenis</Table.Th>
                                        <Table.Th align="center">Status</Table.Th>
                                        <Table.Th>Respons Service</Table.Th>
                                    </Table.Tr>
                                </Table.Thead>
                                <Table.Tbody>
                                    {rows.map((log, index) => (
                                        <Table.Tr key={log.id} className="align-top">
                                            <Table.Td>{index + 1 + (currentPage - 1) * perPage}</Table.Td>
                                            <Table.Td>{waktu(log)}</Table.Td>
                                            <Table.Td>
                                                <span className="font-semibold text-slate-900 dark:text-white">
                                                    {log.transaction?.invoice || "-"}
                                                </span>
                                            </Table.Td>
                                            <Table.Td>{log.customer?.name || "-"}</Table.Td>
                                            <Table.Td>{log.target_phone || "-"}</Table.Td>
                                            <Table.Td align="center">{renderType(log)}</Table.Td>
                                            <Table.Td align="center">{renderStatus(log)}</Table.Td>
                                            <Table.Td className="whitespace-normal">{log.response || "-"}</Table.Td>
                                        </Table.Tr>
                                    ))}
                                </Table.Tbody>
                            </Table>
                        </Table.Card>

                        <div className="space-y-3 sm:hidden">
                            {rows.map((log) => (
                                <div
                                    key={log.id}
                                    className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 space-y-2"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-slate-900 dark:text-white">
                                            {log.transaction?.invoice || "-"}
                                        </span>
                                        {renderStatus(log)}
                                    </div>
                                    <div className="text-sm text-slate-600 dark:text-slate-300">
                                        {waktu(log)} • {log.customer?.name || "-"} • {log.target_phone || "-"}
                                    </div>
                                    <div className="flex items-center gap-2">{renderType(log)}</div>
                                    <div className="text-sm text-slate-600 dark:text-slate-300">
                                        {log.response || "-"}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </>
                ) : (
                    <Table.Card title="Log Pengiriman Struk WhatsApp">
                        <Table>
                            <Table.Tbody>
                                <Table.Empty
                                    colSpan={8}
                                    message={
                                        hasActiveFilters
                                            ? "Tidak ada log sesuai filter."
                                            : "Pengiriman struk WhatsApp akan muncul di sini."
                                    }
                                >
                                    <div className="mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-full bg-slate-100 dark:bg-slate-800">
                                        <IconDatabaseOff size={32} className="text-slate-400" strokeWidth={1.5} />
                                    </div>
                                    <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200">
                                        Belum Ada Log Pengiriman
                                    </h3>
                                </Table.Empty>
                            </Table.Tbody>
                        </Table>
                    </Table.Card>
                )}

                {links.length > 3 && <Pagination links={links} />}
            </div>
        </>
    );
}

WhatsappLogs.layout = (page) => <DashboardLayout children={page} />;
