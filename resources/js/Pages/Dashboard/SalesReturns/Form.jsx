import { Fragment, useEffect, useMemo } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button from "@/Components/UI/Button";
import Checkbox from "@/Components/UI/Checkbox";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";
import Table from "@/Components/UI/Table";
import Textarea from "@/Components/UI/Textarea";
import Select from "@/Components/UI/Select";
import PageHeader from "@/Components/UI/PageHeader";
import { IconArrowLeft, IconCheck, IconDeviceFloppy } from "@tabler/icons-react";
import toast from "react-hot-toast";
import Badge from "@/Components/UI/Badge";
import { formatCurrency, formatDateTime } from "@/Utils/format";
import { salesReturnStatus } from "@/Utils/status";

export default function SalesReturnForm({
    title,
    transaction,
    salesReturn = null,
    submitRoute,
    submitMethod = "post",
    canEdit = true,
    canComplete = false,
    completeRoute = null,
}) {
    const itemDefaults = useMemo(
        () =>
            transaction.details.map((detail) => ({
                transaction_detail_id: detail.id,
                qty_return: detail.draft_item?.qty_return ?? 0,
                return_reason: detail.draft_item?.return_reason ?? "",
                restock_to_inventory:
                    detail.draft_item?.restock_to_inventory ?? true,
                modifiers: (detail.modifiers ?? []).map((modifier) => ({
                    transaction_detail_modifier_id: modifier.id,
                    qty_return: modifier.draft_qty_return ?? 0,
                })),
            })),
        [transaction.details]
    );

    const form = useForm({
        return_type:
            salesReturn?.return_type && transaction.customer
                ? salesReturn.return_type
                : "refund_cash",
        notes: salesReturn?.notes ?? "",
        items: itemDefaults,
    });
    const { setData } = form;

    useEffect(() => {
        setData({
            return_type:
                salesReturn?.return_type && transaction.customer
                    ? salesReturn.return_type
                    : "refund_cash",
            notes: salesReturn?.notes ?? "",
            items: itemDefaults,
        });
    }, [salesReturn, itemDefaults, setData, transaction.customer]);

    const itemStates = useMemo(() => {
        const itemMap = new Map(
            form.data.items.map((item) => [item.transaction_detail_id, item])
        );

        return transaction.details.map((detail) => {
            const current = itemMap.get(detail.id) ?? {
                qty_return: 0,
                return_reason: "",
                restock_to_inventory: true,
            };
            const qtyReturn = Number(current.qty_return || 0);
            // Nominal per komponen, sama persis dengan server
            // (SalesReturnService): komponen produk dibagi qty produk,
            // tiap modifier dibagi qty modifier-nya, masing-masing
            // kumulatif terhadap retur selesai sebelumnya, ditambah
            // porsi PPN exclusive komponen yang diretur.
            const cumulative = (total, before, qty, sold) =>
                Math.round((total * Math.min(before + qty, sold)) / sold) -
                Math.round((total * Math.min(before, sold)) / sold);
            const qtySold = Math.max(1, Number(detail.qty || 0));
            const returnedBefore = Number(detail.returned_completed_qty || 0);
            const productTotal = Number(
                detail.product_total ?? detail.price ?? 0
            );
            let subtotal =
                cumulative(productTotal, returnedBefore, qtyReturn, qtySold) +
                cumulative(
                    Number(detail.product_tax_allocation || 0),
                    returnedBefore,
                    qtyReturn,
                    qtySold
                );

            const choiceMap = new Map(
                (current.modifiers ?? []).map((modifier) => [
                    modifier.transaction_detail_modifier_id,
                    Number(modifier.qty_return || 0),
                ])
            );
            const modifiers = (detail.modifiers ?? []).map((modifier) => {
                const modifierQtyReturn = choiceMap.get(modifier.id) ?? 0;
                const modifierSold = Math.max(1, Number(modifier.qty || 0));
                const modifierBefore = Number(
                    modifier.returned_completed_qty || 0
                );
                const modifierSubtotal =
                    cumulative(
                        Number(modifier.total || 0),
                        modifierBefore,
                        modifierQtyReturn,
                        modifierSold
                    ) +
                    cumulative(
                        Number(modifier.tax_allocation || 0),
                        modifierBefore,
                        modifierQtyReturn,
                        modifierSold
                    );
                subtotal += modifierSubtotal;

                return {
                    ...modifier,
                    qty_return: modifierQtyReturn,
                    subtotal: modifierSubtotal,
                };
            });

            return {
                ...detail,
                modifiers,
                qty_return: qtyReturn,
                modifier_qty_return: modifiers.reduce(
                    (carry, modifier) => carry + modifier.qty_return,
                    0
                ),
                return_reason: current.return_reason || "",
                restock_to_inventory: Boolean(current.restock_to_inventory),
                subtotal,
            };
        });
    }, [form.data.items, transaction.details]);

    const summary = useMemo(() => {
        const selectedItems = itemStates.filter(
            (item) => item.qty_return > 0 || item.modifier_qty_return > 0
        );
        const totalItems = selectedItems.reduce(
            (carry, item) => carry + item.qty_return + item.modifier_qty_return,
            0
        );
        const totalAmount = selectedItems.reduce(
            (carry, item) => carry + item.subtotal,
            0
        );
        const restockQty = selectedItems.reduce(
            (carry, item) =>
                carry + (item.restock_to_inventory ? item.qty_return : 0),
            0
        );

        let receivableAfter = null;
        let settlementAmount = 0;

        if (
            transaction.payment_method === "pay_later" &&
            transaction.receivable
        ) {
            receivableAfter = Math.max(
                0,
                Number(transaction.receivable.total || 0) - totalAmount
            );
            settlementAmount = Math.max(
                0,
                Number(transaction.receivable.paid || 0) - receivableAfter
            );
        } else if (transaction.payment_status === "paid") {
            settlementAmount = totalAmount;
        }

        const effectiveReturnType =
            !transaction.customer && form.data.return_type === "store_credit"
                ? "refund_cash"
                : form.data.return_type;

        return {
            selectedItemsCount: selectedItems.length,
            totalItems,
            totalAmount,
            restockQty,
            receivableAfter,
            refundAmount:
                effectiveReturnType === "refund_cash" ? settlementAmount : 0,
            creditedAmount:
                effectiveReturnType === "store_credit" ? settlementAmount : 0,
            hasSelectedItems: selectedItems.length > 0,
        };
    }, [
        itemStates,
        form.data.return_type,
        transaction.customer,
        transaction.payment_method,
        transaction.payment_status,
        transaction.receivable,
    ]);

    const updateItem = (transactionDetailId, key, value) => {
        form.setData(
            "items",
            form.data.items.map((item) =>
                item.transaction_detail_id === transactionDetailId
                    ? { ...item, [key]: value }
                    : item
            )
        );
    };

    const updateModifier = (transactionDetailId, modifierId, value) => {
        form.setData(
            "items",
            form.data.items.map((item) =>
                item.transaction_detail_id === transactionDetailId
                    ? {
                          ...item,
                          modifiers: (item.modifiers ?? []).map((modifier) =>
                              modifier.transaction_detail_modifier_id ===
                              modifierId
                                  ? { ...modifier, qty_return: value }
                                  : modifier
                          ),
                      }
                    : item
            )
        );
    };

    const submit = (event) => {
        event.preventDefault();

        form[submitMethod](submitRoute, {
            preserveScroll: true,
            onSuccess: () =>
                toast.success(
                    salesReturn ? "Draft retur diperbarui" : "Draft retur dibuat"
                ),
            onError: () => toast.error("Gagal menyimpan draft retur"),
        });
    };

    const complete = () => {
        router.post(
            completeRoute,
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success("Retur penjualan diselesaikan"),
                onError: () => toast.error("Gagal menyelesaikan retur"),
            }
        );
    };

    return (
        <>
            <Head title={title} />

            <div className="space-y-6">
                <div>
                    <Link
                        href={
                            salesReturn
                                ? route("sales-returns.index")
                                : route("transactions.history")
                        }
                        className="mb-3 inline-flex items-center gap-2 text-sm text-slate-500 hover:text-primary-600"
                    >
                        <IconArrowLeft size={16} />
                        {salesReturn
                            ? "Kembali ke daftar retur"
                            : "Kembali ke riwayat transaksi"}
                    </Link>
                    <PageHeader
                        title={title}
                        description={`Invoice ${transaction.invoice} • ${formatDateTime(transaction.created_at, {
                            dateStyle: "medium",
                            timeStyle: "short",
                        })}`}
                        actions={
                            salesReturn && (
                                <div className="flex items-center gap-2">
                                    <Badge tone={salesReturnStatus[salesReturn.status]?.tone}>
                                        {salesReturnStatus[salesReturn.status]?.label ?? salesReturn.status}
                                    </Badge>
                                    {salesReturn.completed_at && (
                                        <span className="text-xs text-slate-500 dark:text-slate-400">
                                            {formatDateTime(salesReturn.completed_at, {
                                                dateStyle: "medium",
                                                timeStyle: "short",
                                            })}
                                        </span>
                                    )}
                                </div>
                            )
                        }
                    />
                </div>

                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <InfoCard
                        label="Pelanggan"
                        value={transaction.customer?.name || "Umum"}
                    />
                    <InfoCard
                        label="Metode Bayar"
                        value={transaction.payment_method
                            ?.replaceAll("_", " ")
                            .toUpperCase()}
                    />
                    <InfoCard
                        label="Total Transaksi"
                        value={formatCurrency(transaction.grand_total)}
                    />
                    <InfoCard
                        label="Nominal Retur"
                        value={formatCurrency(summary.totalAmount)}
                    />
                </div>

                <form onSubmit={submit} className="space-y-6">
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="mb-4 flex items-center justify-between">
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">
                                Item Retur
                            </h2>
                            {canEdit && (
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    <IconDeviceFloppy size={18} />
                                    {salesReturn ? "Simpan Draft" : "Buat Draft"}
                                </Button>
                            )}
                        </div>

                        <Table className="mt-4">
                            <Table.Thead>
                                <Table.Tr>
                                    <Table.Th>Produk</Table.Th>
                                    <Table.Th>Qty Beli</Table.Th>
                                    <Table.Th>Sudah Retur</Table.Th>
                                    <Table.Th>Sisa</Table.Th>
                                    <Table.Th>Qty Retur</Table.Th>
                                    <Table.Th>Alasan</Table.Th>
                                    <Table.Th>Restock</Table.Th>
                                    <Table.Th>Subtotal</Table.Th>
                                </Table.Tr>
                            </Table.Thead>
                            <Table.Tbody>
                                {itemStates.map((item) => (
                                    <Fragment key={item.id}>
                                    <Table.Tr>
                                        <Table.Td>
                                            <div>
                                                <p className="font-medium text-slate-800 dark:text-slate-100">
                                                    {item.product?.title || "-"}
                                                </p>
                                                <p className="text-xs text-slate-500 dark:text-slate-400">
                                                    {item.product?.barcode ||
                                                        item.product?.sku ||
                                                        "-"}
                                                </p>
                                            </div>
                                        </Table.Td>
                                        <Table.Td>{item.qty}</Table.Td>
                                        <Table.Td>
                                            {item.returned_completed_qty}
                                        </Table.Td>
                                        <Table.Td>{item.remaining_returnable_qty}</Table.Td>
                                        <Table.Td>
                                            <Input
                                                type="number"
                                                min="0"
                                                max={item.remaining_returnable_qty}
                                                aria-label={`Qty retur ${item.product?.title || ""}`}
                                                value={item.qty_return}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "qty_return",
                                                        event.target.value
                                                    )
                                                }
                                                className="h-10 w-24"
                                            />
                                        </Table.Td>
                                        <Table.Td>
                                            <Input
                                                type="text"
                                                aria-label={`Alasan retur ${item.product?.title || ""}`}
                                                value={item.return_reason}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "return_reason",
                                                        event.target.value
                                                    )
                                                }
                                                placeholder="Alasan retur"
                                                className="h-10 min-w-48"
                                            />
                                        </Table.Td>
                                        <Table.Td>
                                            <Checkbox
                                                checked={item.restock_to_inventory}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "restock_to_inventory",
                                                        event.target.checked
                                                    )
                                                }
                                            />
                                        </Table.Td>
                                        <Table.Td>
                                            {formatCurrency(item.subtotal)}
                                        </Table.Td>
                                    </Table.Tr>
                                    {item.modifiers?.length > 0 && (
                                        <Table.Tr key={`${item.id}-modifiers`}>
                                            <Table.Td colSpan={8}>
                                                <div className="space-y-2 pl-4">
                                                    <p className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                                                        Modifier
                                                    </p>
                                                    {item.modifiers.map(
                                                        (modifier) => (
                                                            <div
                                                                key={modifier.id}
                                                                className="flex flex-wrap items-center gap-3 text-sm"
                                                            >
                                                                <span className="min-w-40 font-medium text-slate-700 dark:text-slate-200">
                                                                    {modifier.name}
                                                                </span>
                                                                <span className="text-slate-500 dark:text-slate-400">
                                                                    {formatCurrency(modifier.price_delta)} × beli {modifier.qty}, sudah retur {modifier.returned_completed_qty}, sisa {modifier.remaining_returnable_qty}
                                                                </span>
                                                                <Input
                                                                    type="number"
                                                                    min="0"
                                                                    max={modifier.remaining_returnable_qty}
                                                                    aria-label={`Qty retur modifier ${modifier.name}`}
                                                                    value={modifier.qty_return}
                                                                    disabled={!canEdit}
                                                                    onChange={(event) =>
                                                                        updateModifier(
                                                                            item.id,
                                                                            modifier.id,
                                                                            event.target.value
                                                                        )
                                                                    }
                                                                    className="h-10 w-24"
                                                                />
                                                                <span className="text-slate-500 dark:text-slate-400">
                                                                    {formatCurrency(modifier.subtotal)}
                                                                </span>
                                                            </div>
                                                        )
                                                    )}
                                                </div>
                                            </Table.Td>
                                        </Table.Tr>
                                    )}
                                    </Fragment>
                                ))}
                            </Table.Tbody>
                        </Table>

                        {form.errors.items && (
                            <p className="mt-3 text-sm text-danger-600">
                                {form.errors.items}
                            </p>
                        )}
                    </div>

                    {/* Dua card berdampingan memenuhi lebar konten;
                        bertumpuk lagi di layar kecil. */}
                    <div className="grid w-full gap-6 md:grid-cols-2">
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">
                                Penyelesaian Retur
                            </h2>

                            <div className="space-y-4">
                                <div>
                                    <Field label="Metode Penyelesaian">
                                        <Select
                                            id="return_type"
                                            value={form.data.return_type}
                                            disabled={!canEdit || !transaction.customer}
                                            onChange={(event) =>
                                                form.setData(
                                                    "return_type",
                                                    event.target.value
                                                )
                                            }
                                            className="h-11"
                                        >
                                            <option value="refund_cash">
                                                Refund Tunai
                                            </option>
                                            {transaction.customer && (
                                                <option value="store_credit">
                                                    Saldo Toko / Credit
                                                </option>
                                            )}
                                        </Select>
                                    </Field>
                                    {!transaction.customer && (
                                        <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">
                                            Transaksi tanpa pelanggan hanya
                                            dapat memakai refund tunai.
                                        </p>
                                    )}
                                    {transaction.payment_method === "split" && (
                                        <p className="mt-2 text-xs text-amber-600 dark:text-amber-400">
                                            Transaksi split hanya dapat direfund
                                            sebagai refund tunai pada versi ini.
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <Field label="Catatan">
                                        <Textarea
                                            id="return_notes"
                                            rows={4}
                                            value={form.data.notes}
                                            disabled={!canEdit}
                                            onChange={(event) =>
                                                form.setData(
                                                    "notes",
                                                    event.target.value
                                                )
                                            }
                                            placeholder="Catatan retur"
                                        />
                                    </Field>
                                </div>
                            </div>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">
                                Preview Dampak
                            </h2>

                            <div className="space-y-3 text-sm text-slate-600 dark:text-slate-300">
                                <PreviewRow
                                    label="Item dipilih"
                                    value={`${summary.selectedItemsCount} produk`}
                                />
                                <PreviewRow
                                    label="Total qty retur"
                                    value={`${summary.totalItems} item`}
                                />
                                <PreviewRow
                                    label="Stok kembali"
                                    value={`${summary.restockQty} item`}
                                />
                                <PreviewRow
                                    label="Refund"
                                    value={formatCurrency(summary.refundAmount)}
                                />
                                <PreviewRow
                                    label="Saldo toko"
                                    value={formatCurrency(
                                        summary.creditedAmount
                                    )}
                                />
                                {transaction.receivable && (
                                    <>
                                        <PreviewRow
                                            label="Piutang saat ini"
                                            value={formatCurrency(
                                                transaction.receivable.total
                                            )}
                                        />
                                        <PreviewRow
                                            label="Piutang setelah retur"
                                            value={formatCurrency(
                                                summary.receivableAfter ?? 0
                                            )}
                                        />
                                    </>
                                )}
                                <PreviewRow
                                    label="Nominal retur"
                                    value={formatCurrency(summary.totalAmount)}
                                    strong
                                />
                            </div>

                            {canComplete && (
                                <div className="mt-5">
                                    <Button
                                        type="button"
                                        fullWidth
                                        className="bg-success-500 text-white hover:bg-success-600 disabled:opacity-50"
                                        onClick={complete}
                                        disabled={
                                            !summary.hasSelectedItems ||
                                            form.processing ||
                                            form.isDirty
                                        }
                                    >
                                        <IconCheck size={18} />
                                        Selesaikan Retur
                                    </Button>
                                    {form.isDirty && (
                                        <p className="mt-2 text-xs text-warning-600">
                                            Simpan draft terlebih dulu sebelum
                                            menyelesaikan retur.
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </form>
            </div>
        </>
    );
}

function InfoCard({ label, value }) {
    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
            <p className="text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">
                {label}
            </p>
            <p className="mt-2 text-lg font-semibold text-slate-900 dark:text-white">
                {value}
            </p>
        </div>
    );
}

function PreviewRow({ label, value, strong = false }) {
    return (
        <div className="flex items-center justify-between gap-3">
            <span className="text-slate-500 dark:text-slate-400">{label}</span>
            <span
                className={
                    strong
                        ? "font-semibold text-slate-900 dark:text-white"
                        : "font-medium text-slate-800 dark:text-slate-200"
                }
            >
                {value}
            </span>
        </div>
    );
}

SalesReturnForm.layout = (page) => <DashboardLayout children={page} />;
