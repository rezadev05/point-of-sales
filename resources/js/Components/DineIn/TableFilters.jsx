import Button from "@/Components/UI/Button";
import { IconFilter } from "@tabler/icons-react";

const groupLabelClassName =
    "mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400";

export default function TableFilters({
    areas,
    filterArea,
    filterStatus,
    filters,
    onFilterArea,
    onFilterStatus,
    onOccupancy,
}) {
    return (
        <section
            aria-label="Filter meja"
            className="mb-6 rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 sm:p-5"
        >
            <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold text-slate-700 dark:text-slate-300">
                <IconFilter size={16} aria-hidden="true" className="shrink-0" />
                Filter Meja
            </h2>
            <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                <div className="min-w-0">
                    <p className={groupLabelClassName}>Area</p>
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Filter area meja">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-pressed={!filterArea}
                            onClick={() => onFilterArea("")}
                            className={`min-h-11 px-3 ${
                                !filterArea
                                    ? "bg-primary-100 text-primary-700 dark:bg-primary-900/50 dark:text-primary-400"
                                    : "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700"
                            }`}
                        >
                            Semua
                        </Button>
                        {areas.map((area) => (
                            <Button
                                key={area.id}
                                type="button"
                                variant="ghost"
                                size="sm"
                                aria-pressed={filterArea == area.id}
                                onClick={() => onFilterArea(area.id)}
                                className={`min-h-11 px-3 ${
                                    filterArea == area.id
                                        ? "bg-primary-100 text-primary-700 dark:bg-primary-900/50 dark:text-primary-400"
                                        : "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700"
                                }`}
                            >
                                {area.name}
                            </Button>
                        ))}
                    </div>
                </div>
                <div className="min-w-0">
                    <p className={groupLabelClassName}>Status</p>
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Filter status meja">
                        {[['all', 'Semua status'], ['active', 'Aktif'], ['inactive', 'Nonaktif']].map(([status, label]) => (
                            <Button
                                key={status}
                                type="button"
                                variant="ghost"
                                size="sm"
                                aria-pressed={filterStatus === status}
                                onClick={() => onFilterStatus(status)}
                                className={`min-h-11 px-3 ${
                                    filterStatus === status
                                        ? "bg-slate-800 text-white dark:bg-slate-200 dark:text-slate-900"
                                        : "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700"
                                }`}
                            >
                                {label}
                            </Button>
                        ))}
                    </div>
                </div>
                <div className="min-w-0">
                    <p className={groupLabelClassName}>Okupansi</p>
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Filter okupansi meja">
                        {[["all", "Semua okupansi"], ["available", "Tersedia"], ["occupied", "Terisi"]].map(([value, label]) => (
                            <Button
                                key={value}
                                type="button"
                                variant="ghost"
                                size="sm"
                                aria-pressed={(filters?.occupancy ?? "all") === value}
                                onClick={() => onOccupancy(value)}
                                className={`min-h-11 px-3 ${
                                    (filters?.occupancy ?? "all") === value
                                        ? "bg-primary-100 text-primary-700 dark:bg-primary-900/50 dark:text-primary-400"
                                        : "bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400 hover:bg-slate-200 dark:hover:bg-slate-700"
                                }`}
                            >
                                {label}
                            </Button>
                        ))}
                    </div>
                </div>
            </div>
        </section>
    );
}
