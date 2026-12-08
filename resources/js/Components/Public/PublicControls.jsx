import { Fragment } from "react";
import { Menu, Transition } from "@headlessui/react";
import { useTranslation } from "react-i18next";
import { IconCheck, IconLanguage, IconMoon, IconSun } from "@tabler/icons-react";
import Button, { IconButton } from "@/Components/UI/Button";
import { useTheme } from "@/Context/ThemeSwitcherContext";

const LANGUAGES = [
    { code: "id", label: "Indonesia", short: "ID" },
    { code: "en", label: "English", short: "EN" },
];

const BUTTON_CLASS =
    "p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors";

function applyLanguage(i18n, code) {
    i18n.changeLanguage(code);

    if (typeof window === "undefined") return;

    const url = new URL(window.location.href);
    if (code === "id") {
        url.searchParams.delete("lang");
    } else {
        url.searchParams.set("lang", code);
    }
    window.history.replaceState(window.history.state, "", url);
}

export function ThemeToggle() {
    const { darkMode, themeSwitcher } = useTheme();
    const { t } = useTranslation("landing");
    const label = darkMode ? t("nav.themeToLight") : t("nav.themeToDark");

    return (
        <IconButton
            type="button"
            variant="ghost"
            onClick={themeSwitcher}
            label={label}
            title={label}
            className={BUTTON_CLASS}
        >
            {darkMode ? (
                <IconSun size={20} strokeWidth={1.5} className="text-amber-500" />
            ) : (
                <IconMoon size={20} strokeWidth={1.5} />
            )}
        </IconButton>
    );
}

export function LanguageMenu() {
    const { t, i18n } = useTranslation("landing");
    const currentCode = (i18n.language || "id").split("-")[0];
    const current = LANGUAGES.find((lang) => lang.code === currentCode) || LANGUAGES[0];

    return (
        <Menu as="div" className="relative">
            <Menu.Button
                type="button"
                aria-label={t("nav.language")}
                title={t("nav.language")}
                className={`${BUTTON_CLASS} flex items-center gap-1.5`}
            >
                <IconLanguage size={20} strokeWidth={1.5} />
                <span className="hidden sm:inline text-xs font-semibold">
                    {current.short}
                </span>
            </Menu.Button>

            <Transition
                as={Fragment}
                enter="transition ease-out duration-100"
                enterFrom="transform opacity-0 scale-95"
                enterTo="transform opacity-100 scale-100"
                leave="transition ease-in duration-75"
                leaveFrom="transform opacity-100 scale-100"
                leaveTo="transform opacity-0 scale-95"
            >
                <Menu.Items className="absolute right-0 mt-2 w-44 origin-top-right rounded-xl bg-white dark:bg-slate-800 shadow-lg ring-1 ring-slate-200 dark:ring-slate-700 focus:outline-none overflow-hidden p-1 z-50">
                    {LANGUAGES.map((lang) => (
                        <Menu.Item key={lang.code} as={Fragment}>
                            {({ active }) => (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    fullWidth
                                    onClick={() => applyLanguage(i18n, lang.code)}
                                    className={`!h-auto justify-between gap-3 px-3 py-2 text-sm font-normal rounded-lg transition-colors hover:bg-slate-100 dark:hover:bg-slate-700 ${
                                        active ? "bg-slate-100 dark:bg-slate-700" : ""
                                    } ${
                                        current.code === lang.code
                                            ? "text-primary-600 dark:text-primary-400 font-semibold hover:text-primary-600 dark:hover:text-primary-400"
                                            : "text-slate-700 dark:text-slate-200 hover:text-slate-700 dark:hover:text-slate-200"
                                    }`}
                                >
                                    <span>{lang.label}</span>
                                    {current.code === lang.code && (
                                        <IconCheck size={14} strokeWidth={2} />
                                    )}
                                </Button>
                            )}
                        </Menu.Item>
                    ))}
                </Menu.Items>
            </Transition>
        </Menu>
    );
}