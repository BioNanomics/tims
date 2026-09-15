import { ref, computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { PageProps, Theme } from '@/types';

const STORAGE_KEY = 'theme';

// Module-level (singleton) state: the theme applies to the whole document,
// so every component that renders a toggle should read/write the same ref
// rather than each holding its own copy.
const preference = ref<Theme>('system');
const media = typeof window !== 'undefined' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
// Tracked reactively (unlike `media.matches` itself) so the `resolved`
// computed below actually re-evaluates when the OS theme changes — a plain
// read of `media.matches` isn't a reactive dependency, so Vue would cache
// the first result and never notice a later 'change' event.
const systemPrefersDark = ref(media?.matches ?? false);
let initialized = false;
let mediaListenerAttached = false;

function readLocalStorage(): Theme | null {
    try {
        const value = localStorage.getItem(STORAGE_KEY);
        return value === 'light' || value === 'dark' || value === 'system' ? value : null;
    } catch {
        return null;
    }
}

function writeLocalStorage(theme: Theme) {
    try {
        localStorage.setItem(STORAGE_KEY, theme);
    } catch {
        // Storage unavailable (private browsing, quota, etc.) — the theme
        // still applies for this page load via the in-memory ref.
    }
}

const resolved = computed<'light' | 'dark'>(() =>
    preference.value === 'system' ? (systemPrefersDark.value ? 'dark' : 'light') : preference.value,
);

function applyToDocument() {
    document.documentElement.classList.toggle('dark', resolved.value === 'dark');
}

function attachMediaListener() {
    if (mediaListenerAttached || !media) return;
    mediaListenerAttached = true;
    media.addEventListener('change', (e) => {
        systemPrefersDark.value = e.matches;
        if (preference.value === 'system') {
            applyToDocument();
        }
    });
}

/**
 * Read the initial preference (server-saved setting > localStorage > system)
 * and sync the in-memory ref/DOM class to it. The DOM class itself is
 * already set by the inline bootstrap script in app.blade.php before Vue
 * mounts (to avoid a flash); this just brings reactive state in line with it.
 */
function initTheme() {
    if (initialized) return;
    initialized = true;

    const serverPref = document.documentElement.getAttribute('data-theme-pref') as Theme | '' | null;
    preference.value = (serverPref || readLocalStorage() || 'system') as Theme;

    applyToDocument();
    attachMediaListener();
}

async function setTheme(theme: Theme) {
    preference.value = theme;
    writeLocalStorage(theme);
    applyToDocument();

    const page = usePage<PageProps>();
    if (page.props.auth?.user) {
        try {
            await window.axios.patch(route('profile.theme.update'), { theme });
        } catch (e) {
            console.error('Failed to save theme preference:', e);
        }
    }
}

export function useTheme() {
    initTheme();

    return {
        preference,
        resolved,
        setTheme,
    };
}

/**
 * Adopt the account's saved theme, but only if this browser has never
 * stored a preference of its own. Covers logging in on a new device via an
 * Inertia SPA navigation, which (unlike a full page load) doesn't re-run
 * app.blade.php's bootstrap script. Safe to call on every navigation: once
 * localStorage is populated (by this or any explicit choice), it's a no-op.
 */
export function syncThemeFromServerOnFirstVisit(serverTheme: Theme | null) {
    if (!serverTheme || readLocalStorage() !== null) return;

    preference.value = serverTheme;
    writeLocalStorage(serverTheme);
    applyToDocument();
}
