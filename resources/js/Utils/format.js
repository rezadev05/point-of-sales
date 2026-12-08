const currencyFormatter = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    minimumFractionDigits: 0,
});

const numberFormatter = new Intl.NumberFormat("id-ID");

const dateComponentKeys = [
    "weekday",
    "era",
    "year",
    "month",
    "day",
    "hour",
    "minute",
    "second",
    "timeZoneName",
];

function resolveDateOptions(defaults, options = {}) {
    const next = { ...(options || {}) };
    const hasStyle = "dateStyle" in next || "timeStyle" in next;
    const hasComponent = dateComponentKeys.some((key) => key in next);
    const merged = { ...defaults, ...next };

    if (hasStyle) {
        dateComponentKeys.forEach((key) => delete merged[key]);
    }

    if (hasComponent && !hasStyle) {
        delete merged.dateStyle;
        delete merged.timeStyle;
    }

    return merged;
}

function toDate(value) {
    if (!value) return null;
    const date = value instanceof Date ? value : new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
}

export function formatCurrency(value = 0) {
    return currencyFormatter.format(Number(value ?? 0));
}

export function formatNumber(value = 0, options = {}) {
    if (!options || Object.keys(options).length === 0) {
        return numberFormatter.format(Number(value ?? 0));
    }
    return new Intl.NumberFormat("id-ID", options).format(Number(value ?? 0));
}

export function formatPercentage(value = 0) {
    return formatNumber(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function formatDate(value, options = {}) {
    const date = toDate(value);
    if (!date) return "-";
    return new Intl.DateTimeFormat(
        "id-ID",
        resolveDateOptions(
            {
                day: "2-digit",
                month: "short",
                year: "numeric",
            },
            options
        )
    ).format(date);
}

export function formatDateTime(value, options = {}) {
    const date = toDate(value);
    if (!date) return "-";
    return new Intl.DateTimeFormat(
        "id-ID",
        resolveDateOptions(
            {
                dateStyle: "full",
                timeStyle: "short",
            },
            options
        )
    ).format(date);
}

export function formatTime(value, options = {}) {
    const date = toDate(value);
    if (!date) return "-";
    return new Intl.DateTimeFormat(
        "id-ID",
        resolveDateOptions(
            {
                hour: "2-digit",
                minute: "2-digit",
            },
            options
        )
    ).format(date);
}

// Partial release dates ("2026", "2026-08", "2026-11-29") in id/en, used by
// the public roadmap. Kept verbatim from its former local implementation so
// the rendered text does not change.
export function formatPartialDate(value, lang) {
    const locale = lang === "en" ? "en-US" : "id-ID";
    if (/^\d{4}$/.test(value)) return value;
    const [year, month, day] = value.split("-").map(Number);
    const options = day
        ? { day: "numeric", month: "short", year: "numeric" }
        : { month: "short", year: "numeric" };
    return new Intl.DateTimeFormat(locale, options).format(
        new Date(year, month - 1, day || 1)
    );
}

export function formatLongDate(value, lang) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return formatPartialDate(value, lang);
    const locale = lang === "en" ? "en-US" : "id-ID";
    const [year, month, day] = value.split("-").map(Number);
    return new Intl.DateTimeFormat(locale, {
        day: "numeric",
        month: "long",
        year: "numeric",
    }).format(new Date(year, month - 1, day));
}
