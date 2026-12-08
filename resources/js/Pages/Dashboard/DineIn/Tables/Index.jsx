import { useState, useEffect, useRef, useCallback } from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/UI/PageHeader";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import Button, { IconButton } from "@/Components/UI/Button";
import {
    IconCirclePlus,
    IconDatabaseOff,
    IconFilter,
    IconPencilCog,
    IconTrash,
    IconDownload,
} from "@tabler/icons-react";
import Table from "@/Components/UI/Table";
import EmptyState from "@/Components/UI/EmptyState";
import ConfirmDialog from "@/Components/UI/ConfirmDialog";
import OpenTableModal from "@/Components/DineIn/OpenTableModal";
import BillDrawer from "@/Components/DineIn/BillDrawer";
import FloorMap from "@/Components/DineIn/FloorMap";
import TableFilters from "@/Components/DineIn/TableFilters";
import TableFormModal from "@/Components/DineIn/TableFormModal";
import { useAuthorization } from "@/Utils/authorization";
import toast from "react-hot-toast";

const defaultFilters = {
    area_id: "",
    is_active: "all",
    occupancy: "all",
};

export default function Index({
    tables,
    areas,
    sessions = [],
    customers = [],
    paymentGateways = [],
    defaultPaymentGateway = "cash",
    bankAccounts = [],
    transactionFields = [],
    filters,
}) {
    const { can } = useAuthorization();
    const { flash } = usePage().props;

    // Info berhasil/gagal datang dari flash controller. Penolakan server
    // (mis. hapus meja yang sudah dibuka, bayar bill saat shift belum
    // dibuka) adalah redirect back + flash error yang bagi Inertia tetap
    // kunjungan sukses, jadi toast tidak boleh hardcoded di onSuccess.
    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
    }, [flash]);

    const canCreate = can("dine-tables-create");
    const canUpdate = can("dine-tables-update");
    const canDelete = can("dine-tables-delete");
    const canAccess = can("dine-tables-access");

    const [selectedTable, setSelectedTable] = useState(null);
    const [modalOpen, setModalOpen] = useState(false);
    const [editingTable, setEditingTable] = useState(null);
    const [confirmingTable, setConfirmingTable] = useState(null);
    // Filter mengikuti pola dashboard/transactions/history: draft filterData
    // di panel dropdown, diterapkan lewat tombol Cari. filterArea/filterStatus
    // adalah nilai yang sedang terpasang (dari server) untuk Tambah Meja dan
    // empty state.
    const filterArea = filters?.area_id || "";
    const filterStatus = filters?.is_active || "all";
    const [showFilters, setShowFilters] = useState(false);
    const [filterData, setFilterData] = useState({
        ...defaultFilters,
        area_id: filters?.area_id || "",
        is_active: filters?.is_active || "all",
        occupancy: filters?.occupancy || "all",
    });

    useEffect(() => {
        setFilterData({
            ...defaultFilters,
            area_id: filters?.area_id || "",
            is_active: filters?.is_active || "all",
            occupancy: filters?.occupancy || "all",
        });
    }, [filters]);

    const hasActiveFilters =
        filterData.area_id ||
        filterData.is_active !== "all" ||
        filterData.occupancy !== "all";
    const [activeView, setActiveView] = useState("grid");
    const [openTableTarget, setOpenTableTarget] = useState(null);
    const [activeSessionId, setActiveSessionId] = useState(null);
    const [selectedBillId, setSelectedBillId] = useState(null);
    const canProcessBills = can("dine-bills-process");
    const sessionsById = Object.fromEntries((sessions ?? []).map((session) => [session.dine_table_id, session]));
    const activeSession = activeSessionId
        ? (sessions ?? []).find((session) => session.id === activeSessionId)
        : null;
    const svgRef = useRef(null);

    const { data, setData, post, patch, processing, errors, reset } = useForm({
        dine_area_id: "",
        name: "",
        capacity: 4,
        shape: "square",
        pos_x: 0,
        pos_y: 0,
        sort_order: 0,
        is_active: true,
    });

    const gridWidth = 25;
    const gridHeight = 15;

    const handleMoveTable = useCallback(
        (table, x, y) => {
            if (!canUpdate) return;
            const clampedX = Math.max(0, Math.min(gridWidth - 1, x));
            const clampedY = Math.max(0, Math.min(gridHeight - 1, y));

            // JANGAN pakai patch() dari useForm di sini: useForm selalu
            // mengirim data form-nya sendiri dan mengabaikan opsi `data`
            // (Inertia @inertiajs/react 3.x: submit memakai dataRef.current,
            // dan router.patch menimpa `data` di options dengan argumen
            // data posisional). Akibatnya seret mengirim name: "" dan
            // pos 0,0, gagal validasi 422 secara diam-diam, dan meja kembali
            // ke posisi semula. router.patch mengirim payload ini apa adanya.
            router.patch(
                route("dine-tables.update", table.id),
                {
                    dine_area_id: table.dine_area_id ?? null,
                    name: table.name,
                    capacity: table.capacity,
                    shape: table.shape,
                    pos_x: clampedX,
                    pos_y: clampedY,
                    sort_order: table.sort_order,
                    is_active: table.is_active,
                    // Toast posisi dari sini; server tidak ikut flash
                    // "Meja berhasil diperbarui." agar tidak dobel.
                    silent: true,
                },
                {
                    onSuccess: () => toast.success("Posisi meja diperbarui."),
                    onError: () => toast.error("Gagal memindahkan meja."),
                    preserveScroll: true,
                },
            );
        },
        [canUpdate]
    );

    const openCreate = () => {
        setEditingTable(null);
        const occupiedPositions = new Set(tables.map((table) => `${table.pos_x},${table.pos_y}`));
        let position = { pos_x: 0, pos_y: 0 };
        for (let y = 0; y < gridHeight; y += 1) {
            const x = Array.from({ length: gridWidth }, (_, index) => index).find(
                (column) => !occupiedPositions.has(`${column},${y}`)
            );
            if (x !== undefined) {
                position = { pos_x: x, pos_y: y };
                break;
            }
        }
        reset({
            // Filter "Tanpa Area" ("none") bukan id area: meja baru mengikuti
            // filter itu sebagai tanpa area, bukan mengirim "none" ke server.
            dine_area_id: filterArea === "none" ? "" : filterArea || (areas[0]?.id ?? ""),
            name: "",
            capacity: 4,
            shape: "square",
            ...position,
            sort_order: tables.length,
            is_active: true,
        });
        setModalOpen(true);
    };

    const openEdit = (table) => {
        setEditingTable(table);
        setData({
            dine_area_id: table.dine_area_id ?? "",
            name: table.name,
            capacity: table.capacity,
            shape: table.shape,
            pos_x: table.pos_x,
            pos_y: table.pos_y,
            sort_order: table.sort_order,
            is_active: table.is_active,
        });
        setModalOpen(true);
    };

    const submit = (e) => {
        e.preventDefault();
        const onSuccess = () => {
            setModalOpen(false);
        };
        const onError = () => toast.error("Gagal menyimpan meja.");

        if (editingTable) {
            patch(route("dine-tables.update", editingTable.id), { onSuccess, onError });
        } else {
            post(route("dine-tables.store"), { onSuccess, onError });
        }
    };

    const handleDelete = () => {
        if (!confirmingTable) return;
        router.delete(route("dine-tables.destroy", confirmingTable.id), {
            onError: () => toast.error("Gagal menghapus meja."),
            onFinish: () => setConfirmingTable(null),
        });
    };

    const handleFilterChange = (field, value) => {
        setFilterData((prev) => ({
            ...prev,
            [field]: value,
        }));
    };

    const applyFilters = (event) => {
        event.preventDefault();
        setSelectedTable(null);
        router.get(
            route("dine-tables.index"),
            {
                ...(filterData.area_id ? { area_id: filterData.area_id } : {}),
                ...(filterData.is_active !== "all" ? { is_active: filterData.is_active } : {}),
                ...(filterData.occupancy !== "all" ? { occupancy: filterData.occupancy } : {}),
            },
            { preserveScroll: true, preserveState: true }
        );
        setShowFilters(false);
    };

    const resetFilters = () => {
        setFilterData(defaultFilters);
        setSelectedTable(null);
        router.get(route("dine-tables.index"), {}, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });
    };

    const handleSelectTable = (table) => {
        setSelectedTable(table);
        const session = sessionsById[table.id];
        if (session && canProcessBills) {
            setActiveSessionId(session.id);
            setSelectedBillId(
                (session.bills ?? []).find((bill) => bill.status === "open")?.id ?? null
            );
        }
    };

    const downloadQr = (table) => {
        window.open(route("dine-tables.qr", table.id), "_blank");
    };

    return (
        <>
            <Head title="Meja Dine-In" />

            <PageHeader
                className="mb-6"
                title="Meja Dine-In"
                description={`${tables.length} meja ditampilkan`}
                actions={
                    <>
                        {canAccess && (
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
                        )}
                        <Button
                            variant="secondary"
                            onClick={() => setActiveView(activeView === "grid" ? "list" : "grid")}
                        >
                            {activeView === "grid" ? "Daftar" : "Peta"}
                        </Button>
                        {canCreate && (
                            <Button
                                className="shadow-lg shadow-primary-500/30"
                                onClick={openCreate}
                            >
                                <IconCirclePlus size={18} strokeWidth={1.5} />
                                Tambah Meja
                            </Button>
                        )}
                    </>
                }
            />

            {canAccess && (
                <TableFilters
                    showFilters={showFilters}
                    areas={areas}
                    filterData={filterData}
                    hasActiveFilters={hasActiveFilters}
                    onChange={handleFilterChange}
                    onApply={applyFilters}
                    onReset={resetFilters}
                />
            )}

            {tables.length === 0 ? (
                <EmptyState
                    icon={IconDatabaseOff}
                    title={
                        filterArea || filterStatus !== "all"
                            ? "Tidak Ada Meja yang Cocok"
                            : "Belum Ada Meja"
                    }
                    description={
                        filterArea || filterStatus !== "all"
                            ? "Coba ubah filter area atau status."
                            : "Tambahkan meja dine-in pertama Anda."
                    }
                    className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800"
                    action={
                        canCreate &&
                        !filterArea &&
                        filterStatus === "all" && (
                            <Button onClick={openCreate}>
                                <IconCirclePlus size={18} />
                                Tambah Meja
                            </Button>
                        )
                    }
                />
            ) : activeView === "grid" ? (
                <FloorMap
                    tables={tables}
                    gridWidth={gridWidth}
                    gridHeight={gridHeight}
                    svgRef={svgRef}
                    canUpdate={canUpdate}
                    canAccess={canAccess}
                    canProcessBills={canProcessBills}
                    selectedTable={selectedTable}
                    onMoveTable={canUpdate ? handleMoveTable : null}
                    onSelect={handleSelectTable}
                    onOpenTable={setOpenTableTarget}
                    onDownloadQr={downloadQr}
                    onEdit={openEdit}
                />
            ) : tables.length > 0 ? (
                <Table.Card title={"Daftar Meja"}>
                    <Table>
                        <Table.Thead>
                            <Table.Tr>
                                <Table.Th>Meja</Table.Th>
                                <Table.Th>Area</Table.Th>
                                <Table.Th>Kapasitas</Table.Th>
                                <Table.Th>Status</Table.Th>
                                <Table.Th></Table.Th>
                            </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                            {tables.map((table) => (
                                <Table.Tr
                                    className="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"
                                    key={table.id}
                                >
                                    <Table.Td>
                                        <div className="flex items-center gap-2">
                                            <span className={`inline-block w-3 h-3 rounded-sm ${table.shape === "circle" ? "rounded-full" : ""} ${table.is_active ? "bg-primary-500" : "bg-slate-300 dark:bg-slate-600"}`} />
                                            <span className="text-sm font-medium text-slate-800 dark:text-slate-200">
                                                {table.name}
                                            </span>
                                        </div>
                                    </Table.Td>
                                    <Table.Td>
                                        <span className="text-sm text-slate-500 dark:text-slate-400">
                                            {table.area?.name ?? "Tanpa Area"}
                                        </span>
                                    </Table.Td>
                                    <Table.Td>
                                        <span className="text-sm text-slate-500 dark:text-slate-400">
                                            {table.capacity} org
                                        </span>
                                    </Table.Td>
                                    <Table.Td>
                                        <span
                                            className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${
                                                table.is_active
                                                    ? "bg-success-100 text-success-700 dark:bg-success-900/50 dark:text-success-400"
                                                    : "bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400"
                                            }`}
                                        >
                                            {table.is_active ? "Aktif" : "Nonaktif"}
                                        </span>
                                    </Table.Td>
                                    <Table.Td>
                                        <div className="flex gap-2 justify-end">
                                            {canAccess && (
                                                <IconButton
                                                    label={`Buka QR ${table.name}`}
                                                    variant="secondary"
                                                    onClick={() => downloadQr(table)}
                                                    className="bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-400"
                                                >
                                                    <IconDownload size={16} strokeWidth={1.5} />
                                                </IconButton>
                                            )}
                                            {canUpdate && (
                                                <IconButton
                                                    label={`Edit ${table.name}`}
                                                    variant="secondary"
                                                    onClick={() => openEdit(table)}
                                                    className="bg-warning-100 text-warning-600 hover:bg-warning-200 dark:border-warning-800 dark:bg-warning-900/50 dark:text-warning-400"
                                                >
                                                    <IconPencilCog size={16} strokeWidth={1.5} />
                                                </IconButton>
                                            )}
                                            {canDelete && (
                                                <IconButton
                                                    label={`Hapus ${table.name}`}
                                                    variant="secondary"
                                                    onClick={() => setConfirmingTable(table)}
                                                    className="bg-danger-100 text-danger-600 hover:bg-danger-200 dark:border-danger-800 dark:bg-danger-900/50 dark:text-danger-400"
                                                >
                                                    <IconTrash size={16} strokeWidth={1.5} />
                                                </IconButton>
                                            )}
                                        </div>
                                    </Table.Td>
                                </Table.Tr>
                            ))}
                        </Table.Tbody>
                    </Table>
                </Table.Card>
            ) : (
                <EmptyState
                    icon={IconDatabaseOff}
                    title="Belum Ada Meja"
                    description="Tambahkan meja dine-in pertama Anda."
                    className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800"
                    action={
                        canCreate && (
                            <Button onClick={openCreate}>
                                <IconCirclePlus size={18} />
                                Tambah Meja
                            </Button>
                        )
                    }
                />
            )}

            <TableFormModal
                open={modalOpen}
                onClose={() => setModalOpen(false)}
                editingTable={editingTable}
                data={data}
                setData={setData}
                errors={errors}
                processing={processing}
                onSubmit={submit}
                areas={areas}
                gridWidth={gridWidth}
                gridHeight={gridHeight}
            />

            <ConfirmDialog
                open={Boolean(confirmingTable)}
                onClose={() => setConfirmingTable(null)}
                onConfirm={handleDelete}
                title="Hapus Meja"
                description={`Hapus meja "${confirmingTable?.name}"?`}
            />

            <OpenTableModal
                show={Boolean(openTableTarget)}
                table={openTableTarget}
                onClose={() => setOpenTableTarget(null)}
                onSuccess={() => setOpenTableTarget(null)}
            />

            <BillDrawer
                session={activeSession}
                tables={tables}
                sessions={sessions}
                customers={customers}
                paymentGateways={paymentGateways}
                defaultPaymentGateway={defaultPaymentGateway}
                bankAccounts={bankAccounts}
                transactionFields={transactionFields}
                selectedBillId={selectedBillId}
                onSelectBill={setSelectedBillId}
                onClose={() => {
                    setActiveSessionId(null);
                    setSelectedBillId(null);
                }}
            />
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;