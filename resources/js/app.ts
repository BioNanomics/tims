import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, DefineComponent, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { syncThemeFromServerOnFirstVisit, useTheme } from '@/composables/useTheme';
import type { PageProps } from '@/types';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        // Bring reactive theme state in line with the class the inline
        // bootstrap script in app.blade.php already applied pre-mount.
        useTheme();

        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#3b82f6',
    },
});

// If this browser has never stored a theme (a new device, or a first visit
// right after logging in via an Inertia SPA navigation — which doesn't
// re-run the blade bootstrap script), adopt the account's saved theme as
// soon as it shows up in shared page props.
router.on('navigate', (event) => {
    const props = event.detail.page.props as unknown as PageProps;
    syncThemeFromServerOnFirstVisit(props.auth?.theme ?? null);
});
