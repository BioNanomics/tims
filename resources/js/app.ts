import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, DefineComponent, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { syncThemeFromServer } from '@/composables/useTheme';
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
        // bootstrap script in app.blade.php already applied pre-mount, and
        // record whether a user is logged in.
        syncThemeFromServer((props.initialPage.props as unknown as PageProps).auth);

        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#3b82f6',
    },
});

// Inertia SPA navigations don't re-run the blade bootstrap script, so keep
// the theme in line with the account's saved setting (e.g. right after
// logging in, or when another user logs in on a shared machine).
router.on('navigate', (event) => {
    const props = event.detail.page.props as unknown as PageProps;
    syncThemeFromServer(props.auth);
});
