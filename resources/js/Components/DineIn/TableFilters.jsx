import Button, { IconButton } from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Select from "@/Components/UI/Select";
import { IconFilter, IconSearch, IconX } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

// Panel filter meja mengikuti pola filter dashboard/transactions/history
// (HistoryFilters): dropdown Select di dalam panel yang bisa dibuka/tutup
// lewat tombol Filter, diterapkan dengan tombol Cari dan di-reset dengan
// tombol X. Nilai filter sama seperti sebelumnya: area_id "" = semua area,
// "none" = tanpa area, is_active/occupancy "all" = semua.
export default function TableFilters({
    showFilters,
    areas,
    filterData,
    hasActiveFilters,
    onChange,
    onApply,
    onReset,
}) {
    const { t } = useTranslation();
    if (!showFilters) return null;

    return (
        <section
            aria-label="Filter meja"
            className="mb-6 rounded-2xl border border-slate-200 bg-white p-4 animate-slide-up dark:border-slate-800 dark:bg-slate-900 sm:p-5"
        >
            <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold text-slate-700 dark:text-slate-300">
                <IconFilter size={16} aria-hidden="true" className="shrink-0" />
                Filter Meja
            </h2>
            <form onSubmit={onApply}>
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                    <Field label="Area">
                        <Select
                            aria-label="Filter area meja"
                            value={filterData.area_id}
                            onChange={(e) => onChange("area_id", e.target.value)}
                            className="h-11"
                        >
                            <option value="">Semua Area</option>
                            {areas.map((area) => (
                                <option key={area.id} value={area.id}>
                                    {area.name}
                                </option>
                            ))}
                            <option value="none">Tanpa Area</option>
                        </Select>
                    </Field>
                    <Field label="Status">
                        <Select
                            aria-label="Filter status meja"
                            value={filterData.is_active}
                            onChange={(e) => onChange("is_active", e.target.value)}
                            className="h-11"
                        >
                            <option value="all">Semua status</option>
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </Select>
                    </Field>
                    <Field label="Okupansi">
                        <Select
                            aria-label="Filter okupansi meja"
                            value={filterData.occupancy}
                            onChange={(e) => onChange("occupancy", e.target.value)}
                            className="h-11"
                        >
                            <option value="all">Semua okupansi</option>
                            <option value="available">Tersedia</option>
                            <option value="occupied">Terisi</option>
                        </Select>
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
                                onClick={onReset}
                            >
                                <IconX size={18} />
                            </IconButton>
                        )}
                    </div>
                </div>
            </form>
        </section>
    );
}
