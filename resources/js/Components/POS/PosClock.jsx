import { useEffect, useState } from "react";

export const DEFAULT_TIME_ZONE = "Asia/Jakarta";

function resolveTimeZone(timeZone) {
    if (!timeZone || typeof timeZone !== "string") return DEFAULT_TIME_ZONE;

    try {
        Intl.DateTimeFormat("id-ID", { timeZone });
        return timeZone;
    } catch {
        return DEFAULT_TIME_ZONE;
    }
}

/**
 * Format tanggal + jam (hingga detik) mengikuti zona waktu aplikasi
 * (`appSettings.timezone` dari SharedProps), bukan zona browser kasir.
 */
export function formatPosClock(date, timeZone) {
    const zone = resolveTimeZone(timeZone);
    const value = date instanceof Date ? date : new Date(date);

    return {
        timeZone: zone,
        dateLabel: new Intl.DateTimeFormat("id-ID", {
            timeZone: zone,
            weekday: "long",
            day: "numeric",
            month: "long",
            year: "numeric",
        }).format(value),
        timeLabel: new Intl.DateTimeFormat("id-ID", {
            timeZone: zone,
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
            hourCycle: "h23",
        }).format(value),
    };
}

export default function PosClock({ timeZone }) {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        setNow(new Date());
        const timer = setInterval(() => setNow(new Date()), 1000);
        return () => clearInterval(timer);
    }, []);

    const { dateLabel, timeLabel, timeZone: zone } = formatPosClock(
        now,
        timeZone
    );

    return (
        <div
            className="flex flex-wrap items-baseline gap-x-3 gap-y-0.5"
            title={zone}
        >
            <time
                dateTime={now.toISOString()}
                className="text-lg font-semibold tabular-nums text-slate-800 dark:text-white"
            >
                {timeLabel}
            </time>
            <span className="text-sm text-slate-500 dark:text-slate-400">
                {dateLabel}
            </span>
        </div>
    );
}
