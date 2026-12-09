import Button, { IconButton } from "@/Components/UI/Button";
import Card from "@/Components/UI/Card";
import Checkbox from "@/Components/UI/Checkbox";
import Input from "@/Components/UI/Input";
import Select from "@/Components/UI/Select";
import Table from "@/Components/UI/Table";
import { IconCopy, IconPlus, IconTrash } from "@tabler/icons-react";

// Tabel baris produk untuk tambah massal dan edit massal. Baris yang
// bermasalah ditandai merah dan pesan error server tampil di bawah
// kolomnya, mengikuti kunci products.{baris}.{field}.
export default function BulkProductTable({
    rows,
    categories,
    units,
    mode = "create",
    errors = {},
    onChange,
    onRemove,
    onDuplicate,
    onAdd,
}) {
    const isCreate = mode === "create";
    const rowError = (index, field) => errors[`products.${index}.${field}`];
    const rowHasError = (index) =>
        Object.keys(errors).some((key) => key.startsWith(`products.${index}.`));

    const cell = (index, field, control) => (
        <div className="min-w-28">
            {control}
            {rowError(index, field) && (
                <p className="mt-1 text-xs text-danger-600 dark:text-danger-400">
                    {rowError(index, field)}
                </p>
            )}
        </div>
    );

    const textInput = (index, field, label, props = {}) =>
        cell(
            index,
            field,
            <Input
                aria-label={`${label} baris ${index + 1}`}
                value={rows[index][field] ?? ""}
                invalid={Boolean(rowError(index, field))}
                onChange={(e) => onChange(index, field, e.target.value)}
                {...props}
            />
        );

    return (
        <Card bodyClassName="!p-0 overflow-x-auto">
            <Table className="min-w-[1400px]">
                <Table.Thead>
                    <Table.Tr className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-500 dark:border-slate-800 dark:text-slate-400">
                        <Table.Th className="px-3 py-3 w-10">No</Table.Th>
                        <Table.Th className="px-3 py-3">Nama Produk *</Table.Th>
                        <Table.Th className="px-3 py-3">Kategori *</Table.Th>
                        <Table.Th className="px-3 py-3">SKU *</Table.Th>
                        <Table.Th className="px-3 py-3">Barcode</Table.Th>
                        <Table.Th className="px-3 py-3">Modal *</Table.Th>
                        <Table.Th className="px-3 py-3">Harga Jual *</Table.Th>
                        <Table.Th className="px-3 py-3">{isCreate ? "Stok Awal *" : "Stok"}</Table.Th>
                        <Table.Th className="px-3 py-3">Satuan Utama</Table.Th>
                        <Table.Th className="px-3 py-3">Konversi</Table.Th>
                        <Table.Th className="px-3 py-3">Lacak Stok</Table.Th>
                        <Table.Th className="px-3 py-3">Tipe Pajak</Table.Th>
                        <Table.Th className="px-3 py-3">PPN %</Table.Th>
                        {isCreate && <Table.Th className="px-3 py-3">Aksi</Table.Th>}
                    </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                    {rows.map((row, index) => (
                        <Table.Tr
                            key={row._key ?? row.id ?? index}
                            className={`border-b border-slate-100 align-top dark:border-slate-800 ${
                                rowHasError(index)
                                    ? "bg-danger-50/60 dark:bg-danger-950/30"
                                    : ""
                            }`}
                        >
                            <Table.Td className="px-3 py-2 text-slate-500">{index + 1}</Table.Td>
                            <Table.Td className="px-3 py-2">
                                {textInput(index, "title", "Nama produk", {
                                    placeholder: "Nama produk",
                                })}
                                {row.is_composite && (
                                    <span className="mt-1 inline-block px-2 py-0.5 text-xs font-semibold bg-primary-500 text-white rounded-full">
                                        Komposit
                                    </span>
                                )}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {cell(
                                    index,
                                    "category_id",
                                    <Select
                                        aria-label={`Kategori baris ${index + 1}`}
                                        value={row.category_id ?? ""}
                                        invalid={Boolean(rowError(index, "category_id"))}
                                        onChange={(e) =>
                                            onChange(index, "category_id", e.target.value)
                                        }
                                    >
                                        <option value="">Pilih Kategori</option>
                                        {categories.map((category) => (
                                            <option key={category.id} value={category.id}>
                                                {category.name}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">{textInput(index, "sku", "SKU")}</Table.Td>
                            <Table.Td className="px-3 py-2">{textInput(index, "barcode", "Barcode")}</Table.Td>
                            <Table.Td className="px-3 py-2">
                                {textInput(index, "buy_price", "Modal", {
                                    type: "number",
                                    min: "0",
                                    inputMode: "numeric",
                                })}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {textInput(index, "sell_price", "Harga jual", {
                                    type: "number",
                                    min: "0",
                                    inputMode: "numeric",
                                    disabled: Boolean(row.is_composite),
                                    title: row.is_composite
                                        ? "Harga komposit mengikuti komponennya"
                                        : undefined,
                                })}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {isCreate ? (
                                    textInput(index, "stock", "Stok awal", {
                                        type: "number",
                                        min: "0",
                                        inputMode: "numeric",
                                    })
                                ) : (
                                    <span className="text-slate-600 dark:text-slate-300">
                                        {row.stock}
                                    </span>
                                )}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {cell(
                                    index,
                                    "unit_id",
                                    <Select
                                        aria-label={`Satuan utama baris ${index + 1}`}
                                        value={row.unit_id ?? ""}
                                        invalid={Boolean(rowError(index, "unit_id"))}
                                        onChange={(e) =>
                                            onChange(index, "unit_id", e.target.value)
                                        }
                                    >
                                        <option value="">Bawaan (PCS)</option>
                                        {units.map((unit) => (
                                            <option key={unit.id} value={unit.id}>
                                                {unit.code}
                                                {unit.symbol ? ` (${unit.symbol})` : ""}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {textInput(index, "conversion_factor", "Konversi", {
                                    inputMode: "decimal",
                                })}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                <Checkbox
                                    aria-label={`Lacak stok baris ${index + 1}`}
                                    checked={Boolean(row.track_stock)}
                                    onChange={(e) =>
                                        onChange(index, "track_stock", e.target.checked)
                                    }
                                />
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {cell(
                                    index,
                                    "tax_type",
                                    <Select
                                        aria-label={`Tipe pajak baris ${index + 1}`}
                                        value={row.tax_type ?? "exclusive"}
                                        onChange={(e) =>
                                            onChange(index, "tax_type", e.target.value)
                                        }
                                    >
                                        <option value="exclusive">Exclusive</option>
                                        <option value="inclusive">Inclusive</option>
                                    </Select>
                                )}
                            </Table.Td>
                            <Table.Td className="px-3 py-2">
                                {textInput(index, "tax_rate", "PPN", {
                                    type: "number",
                                    min: "0",
                                    max: "100",
                                    step: "0.01",
                                    inputMode: "decimal",
                                })}
                            </Table.Td>
                            {isCreate && (
                                <Table.Td className="px-3 py-2">
                                    <div className="flex gap-1">
                                        <IconButton
                                            label={`Duplikat baris ${index + 1}`}
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => onDuplicate(index)}
                                        >
                                            <IconCopy size={16} />
                                        </IconButton>
                                        <IconButton
                                            label={`Hapus baris ${index + 1}`}
                                            variant="secondary"
                                            size="sm"
                                            disabled={rows.length <= 1}
                                            onClick={() => onRemove(index)}
                                            className="border-danger-200 text-danger-600 hover:bg-danger-50"
                                        >
                                            <IconTrash size={16} />
                                        </IconButton>
                                    </div>
                                </Table.Td>
                            )}
                        </Table.Tr>
                    ))}
                </Table.Tbody>
            </Table>
            {isCreate && (
                <div className="flex flex-wrap gap-2 p-4">
                    <Button type="button" variant="secondary" onClick={() => onAdd(1)}>
                        <IconPlus size={18} />
                        Tambah Baris
                    </Button>
                    <Button type="button" variant="secondary" onClick={() => onAdd(5)}>
                        <IconPlus size={18} />
                        Tambah 5 Baris
                    </Button>
                    <span className="self-center text-sm text-slate-500 dark:text-slate-400">
                        {rows.length} baris — baris kosong tidak ikut tersimpan.
                    </span>
                </div>
            )}
        </Card>
    );
}
