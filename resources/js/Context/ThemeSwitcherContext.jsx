import { createContext, useContext, useState, useEffect } from 'react';

const ThemeSwitcher = createContext();

const devicePrefersDark = () =>
    typeof window !== 'undefined' &&
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-color-scheme: dark)').matches;

const storedDarkMode = () => {
    try {
        return localStorage.getItem('darkMode');
    } catch {
        return null;
    }
};

export const ThemeSwitcherProvider = ({ children }) => {
    // Pilihan tersimpan (toggle manual) menang; bila belum pernah
    // memilih, ikuti preferensi device (prefers-color-scheme).
    const [darkMode, setDarkMode] = useState(() => {
        const stored = storedDarkMode();
        return stored === null ? devicePrefersDark() : stored === 'true';
    });

    useEffect(() => {
        const root = document.documentElement;
        const toggleTransition = () => {
            root.classList.add('no-transition');
            setTimeout(() => {
                root.classList.remove('no-transition');
            }, 0);
        };

        toggleTransition();

        if (darkMode) {
            document.body.classList.add('dark');
            document.body.classList.remove('light');
        } else {
            document.body.classList.add('light');
            document.body.classList.remove('dark');
        }
    }, [darkMode]);

    // Selama pengguna belum memilih manual, tema mengikuti perubahan
    // preferensi device secara langsung.
    useEffect(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return undefined;
        }

        const media = window.matchMedia('(prefers-color-scheme: dark)');
        const onChange = (event) => {
            if (storedDarkMode() === null) {
                setDarkMode(event.matches);
            }
        };

        media.addEventListener?.('change', onChange);
        return () => media.removeEventListener?.('change', onChange);
    }, []);

    const themeSwitcher = () => {
        const next = !darkMode;
        try {
            localStorage.setItem('darkMode', String(next));
        } catch {
            // Penyimpanan tidak tersedia: tema tetap berganti sesi ini.
        }
        setDarkMode(next);
    };

    return (
        <ThemeSwitcher.Provider value={{ darkMode, themeSwitcher }}>
            {children}
        </ThemeSwitcher.Provider>
    )
}

export const useTheme = () => useContext(ThemeSwitcher);
