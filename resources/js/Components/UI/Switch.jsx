import { cn } from './cn';

export default function Switch({
    id,
    checked = false,
    onChange,
    disabled = false,
    label,
    description,
    className,
    ...props
}) {
    return (
        <button
            {...props}
            id={id}
            type="button"
            role="switch"
            aria-checked={checked}
            disabled={disabled}
            onClick={(event) => {
                event.preventDefault();
                if (disabled) return;
                // Satu jalur aktivasi saja: tidak ada lagi <label> +
                // <input type="checkbox"> yang bisa memicu onChange dua
                // kali atau membuat state DOM dan state React tidak sinkron.
                // Event-nya dibuat mirip event checkbox supaya semua pemakai
                // lama yang membaca e.target.checked tetap jalan.
                onChange?.({ target: { checked: !checked } });
            }}
            className={cn(
                'inline-flex touch-manipulation select-none items-center gap-3 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-slate-900',
                disabled && 'cursor-not-allowed opacity-60',
                className,
            )}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                    checked
                        ? 'bg-primary-600 dark:bg-primary-500'
                        : 'bg-slate-300 dark:bg-slate-700',
                )}
            >
                <span
                    className={cn(
                        'inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform duration-150 dark:bg-slate-100',
                        checked ? 'translate-x-6' : 'translate-x-1',
                    )}
                />
            </span>
            {label || description ? (
                <span className="min-w-0 text-left">
                    {label ? (
                        <span className="block text-sm font-medium text-slate-700 dark:text-slate-200">
                            {label}
                        </span>
                    ) : null}
                    {description ? (
                        <span className="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">
                            {description}
                        </span>
                    ) : null}
                </span>
            ) : null}
        </button>
    );
}
