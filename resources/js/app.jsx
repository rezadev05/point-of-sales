import './bootstrap';
import '../css/app.css';
import './i18n';

import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ThemeSwitcherProvider } from './Context/ThemeSwitcherContext';
import { OnlineStatusProvider } from './Context/OnlineStatusContext';

// Title website dari Pengaturan Umum (shared props appSettings.websiteTitle);
// kosong = Dikasir. Callback title Inertia terpasang hanya menerima judul
// halaman, jadi nilai aktif disimpan di sini: diisi dari initialPage saat
// setup, lalu diperbarui tiap kunjungan Inertia selesai.
let websiteTitle = 'Dikasir';

const titleFromProps = (props) => props?.appSettings?.websiteTitle?.trim() || 'Dikasir';

const syncWebsiteTitle = (props) => {
    const next = titleFromProps(props);

    if (next === websiteTitle) {
        return;
    }

    // Kunjungan yang baru selesai mungkin sudah menggambar title dengan
    // nilai lama; ganti suffix-nya agar tab langsung mengikuti.
    if (document.title === websiteTitle) {
        document.title = next;
    } else if (document.title.endsWith(` - ${websiteTitle}`)) {
        document.title = `${document.title.slice(0, -websiteTitle.length)}${next}`;
    }

    websiteTitle = next;
};

router.on('navigate', (event) => syncWebsiteTitle(event.detail.page.props));
router.on('success', (event) => syncWebsiteTitle(event.detail.page.props));

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js');
    });
}

createInertiaApp({
    title: (title, page) => {
        const appName = page ? titleFromProps(page.props) : websiteTitle;

        return title ? `${title} - ${appName}` : appName;
    },
    resolve: (name) => resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')),
    setup({ el, App, props }) {
        websiteTitle = titleFromProps(props.initialPage?.props);

        const root = createRoot(el);

        root.render(
            <ThemeSwitcherProvider>
                <OnlineStatusProvider>
                    <App {...props} />
                </OnlineStatusProvider>
            </ThemeSwitcherProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});
