import { useEffect, useState } from "react";
import { Head, router, Link } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import Button, { buttonStyles } from "@/Components/UI/Button";
import Pagination from "@/Components/App/Pagination";
import HistoryFilters from "@/Components/POS/HistoryFilters";
import HistoryTable from "@/Components/POS/HistoryTable";
import HistoryMobileList from "@/Components/POS/HistoryMobileList";
import Table from "@/Components/UI/Table";
import PaymentConfirmModal from "@/Components/POS/PaymentConfirmModal";
import { useAuthorization } from "@/Utils/authorization";
import { downloadExport } from "@/Utils/downloadExport";
import { usePasswordConfirm } from "@/Hooks/usePasswordConfirm";
import {
    IconDatabaseOff,
    IconDownload,
    IconReceipt,
    IconFilter,
} from "@tabler/icons-react";

const defaultFilters = {
    invoice: "",
    start_date: "",
    end_date: "",
    warehouse_id: "",
};

const History = ({ transactions, filters, warehouses = [] }) => {
    const { can } = useAuthorization();
    const canCreateSalesReturn = can("sales-returns-create");
    const canConfirmPayment = can("transactions-confirm-payment");
    const canCreateCrmCampaign = can("crm-campaigns-create");
    const canExport = can("transactions-history-export");
    const [exporting, setExporting] = useState(false);
    const [filterData, setFilterData] = useState({
        ...defaultFilters,
        ...filters,
    });
    const [showFilters, setShowFilters] = useState(false);
    const [confirmModal, setConfirmModal] = useState({
        open: false,
        transaction: null,
    });
    const [isConfirming, setIsConfirming] = useState(false);
    const { confirmWithPassword, passwordConfirmDialog } = usePasswordConfirm();

    useEffect(() => {
        setFilterData({
            ...defaultFilters,
            ...filters,
        });
    }, [filters]);

    const handleChange = (field, value) => {
        setFilterData((prev) => ({
            ...prev,
            [field]: value,
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();
        router.get(route("transactions.history"), filterData, {
            preserveScroll: true,
            preserveState: true,
        });
        setShowFilters(false);
    };

    const resetFilters = () => {
        setFilterData(defaultFilters);
        router.get(route("transactions.history"), defaultFilters, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const handleExport = async () => {
        if (exporting) return;
        setExporting(true);
        try {
            const params = Object.fromEntries(
                Object.entries(filterData).filter(([, value]) => value !== "" && value !== null && value !== undefined)
            );
            await downloadExport(
                route("transactions.history.export", params),
                "riwayat-transaksi.xlsx"
            );
        } finally {
            setExporting(false);
        }
    };

    const rows = transactions?.data ?? [];
    const links = transactions?.links ?? [];
    const currentPage = transactions?.current_page ?? 1;
    const perPage = transactions?.per_page
        ? Number(transactions?.per_page)
        : rows.length || 1;

    const hasActiveFilters =
        filterData.invoice || filterData.start_date || filterData.end_date || filterData.warehouse_id;

    const openConfirmModal = (transaction) => {
        setConfirmModal({ open: true, transaction });
    };

    const closeConfirmModal = () => {
        setConfirmModal({ open: false, transaction: null });
    };

    const confirmPayment = () => {
        const transaction = confirmModal.transaction;
        closeConfirmModal();
        confirmWithPassword(
            (password, makeCallbacks) => {
                setIsConfirming(true);
                router.patch(
                    route("transactions.confirm-payment", transaction.id),
                    { current_password: password },
                    makeCallbacks({
                        onFinish: () => setIsConfirming(false),
                    })
                );
            },
            {
                description:
                    "Masukkan password akun Anda untuk mengonfirmasi pembayaran transfer ini.",
                confirmLabel: "Konfirmasi Pembayaran",
            }
        );
    };

    return (
        <>
            <Head title="Riwayat Transaksi" />

            <div className="space-y-6">
                <PageHeader
                    title="Riwayat Transaksi"
                    description={`${transactions?.total || 0} transaksi tercatat`}
                    actions={
                        <>
                            {canExport && (
                                <Button
                                    variant="secondary"
                                    onClick={handleExport}
                                    loading={exporting}
                                    disabled={exporting}
                                >
                                    <IconDownload size={18} />
                                    <span>Export Excel</span>
                                </Button>
                            )}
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
                                href={route("transactions.index")}
                                className={buttonStyles({ className: "shadow-lg shadow-primary-500/30" })}
                            >
                                <IconReceipt size={18} />
                                <span>Transaksi Baru</span>
                            </Link>
                        </>
                    }
                />

                <HistoryFilters
                    showFilters={showFilters}
                    filterData={filterData}
                    warehouses={warehouses}
                    hasActiveFilters={hasActiveFilters}
                    onChange={handleChange}
                    onApply={applyFilters}
                    onReset={resetFilters}
                />

                {rows.length > 0 ? (
                    <>
                        <HistoryTable
                            rows={rows}
                            currentPage={currentPage}
                            perPage={perPage}
                            canCreateSalesReturn={canCreateSalesReturn}
                            canConfirmPayment={canConfirmPayment}
                            canCreateCrmCampaign={canCreateCrmCampaign}
                            onConfirmPayment={openConfirmModal}
                        />
                        <HistoryMobileList
                            rows={rows}
                            currentPage={currentPage}
                            perPage={perPage}
                            canCreateSalesReturn={canCreateSalesReturn}
                            canConfirmPayment={canConfirmPayment}
                            canCreateCrmCampaign={canCreateCrmCampaign}
                            onConfirmPayment={openConfirmModal}
                        />
                    </>
                ) : (
                    <Table.Card title="Riwayat Transaksi">
                        <Table>
                            <Table.Tbody>
                                <Table.Empty
                                    colSpan={9}
                                    message={
                                        hasActiveFilters
                                            ? "Tidak ada transaksi sesuai filter."
                                            : "Transaksi akan muncul di sini."
                                    }
                                >
                                    <div className="mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-full bg-slate-100 dark:bg-slate-800">
                                        <IconDatabaseOff
                                            size={32}
                                            className="text-slate-400"
                                            strokeWidth={1.5}
                                        />
                                    </div>
                                    <h3 className="text-lg font-medium text-slate-800 dark:text-slate-200">
                                        Belum Ada Transaksi
                                    </h3>
                                </Table.Empty>
                            </Table.Tbody>
                        </Table>
                    </Table.Card>
                )}

                {links.length > 3 && <Pagination links={links} />}
            </div>

            <PaymentConfirmModal
                open={confirmModal.open}
                transaction={confirmModal.transaction}
                isConfirming={isConfirming}
                onClose={() => {
                    if (isConfirming) return;
                    closeConfirmModal();
                }}
                onConfirm={confirmPayment}
            />
            {passwordConfirmDialog}
        </>
    );
};

History.layout = (page) => <DashboardLayout children={page} />;

export default History;