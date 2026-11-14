import { ref, computed } from 'vue';
import type { PageProps, Theme } from '@/types';

const STORAGE_KEY = 'theme';

export const SAVE_ERROR_MESSAGE = "Couldn't save your theme preference. Please try again.";

// Module-level (singleton) state: the theme applies to the whole document,
// so every component that renders a toggle should read/write the same ref
// rather than each holding its own copy.
const preference = ref<Theme>('system');
// Set when saving the preference to the account fails. FlashMessages shows
// it, since it's always mounted (the toggle can sit in a menu that closes).
const saveError = ref<string | null>(null);
const media = typeof window !== 'undefined' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
// Tracked reactively (unlike `media.matches` itself) so the `resolved`
// computed below actually re-evaluates when the OS theme changes — a plain
// read of `media.matches` isn't a reactive dependency, so Vue would cache
// the first result and never notice a later 'change' event.
const systemPrefersDark = ref(media?.matches ?? false);
let initialized = false;
let mediaListenerAttached = false;

// Whether a user is logged in (so choices are saved to their account).
// Kept up to date from shared page props by syncThemeFromServer(), instead
// of calling usePage() on every setTheme().
let authenticated = false;
// The account theme most recently seen from the server (page props or the
// blade-rendered data-theme-pref). Only a *change* in this value is adopted
// — see syncThemeFromServer().
let lastServerTheme: Theme | null = null;
// Saves run one at a time so the server can't commit them out of order
// (e.g. arrow-keying Light -> Dark -> System quickly). While one is in
// flight, only the most recent choice is kept and sent next.
let queuedTheme: Theme | null = null;
let flushing: Promise<void> | null = null;
// What to fall back to if the latest save fails: the theme the account is
// known to hold (the preference before this round of changes, then each
// successfully saved value).
let revertTheme: Theme = 'system';

function isTheme(value: unknown): value is Theme {
    return value === 'light' || value === 'dark' || value === 'system';
}

function readLocalStorage(): Theme | null {
    try {
        const value = localStorage.getItem(STORAGE_KEY);
        return isTheme(value) ? value : null;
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

function applyPreference(theme: Theme) {
    preference.value = theme;
    writeLocalStorage(theme);
    applyToDocument();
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

    const serverPref = document.documentElement.getAttribute('data-theme-pref');
    lastServerTheme = isTheme(serverPref) ? serverPref : null;
    preference.value = lastServerTheme || readLocalStorage() || 'system';

    applyToDocument();
    attachMediaListener();
}

async function flushSaves() {
    while (queuedTheme !== null) {
        const theme = queuedTheme;
        queuedTheme = null;
        try {
            await window.axios.patch(route('profile.theme.update'), { theme });
            revertTheme = theme;
        } catch (e) {
            console.error('Failed to save theme preference:', e);
            // A newer choice is queued; let its save decide.
            if (queuedTheme !== null) continue;
            // The server copy wins on the next full page load, so keeping the
            // unsaved theme would silently flip back later. Revert now and say so.
            applyPreference(revertTheme);
            saveError.value = SAVE_ERROR_MESSAGE;
        }
    }
}

/**
 * Apply a theme immediately and, for a logged-in user, save it to their
 * account. Resolves once every save started so far has settled.
 */
function setTheme(theme: Theme): Promise<void> {
    if (!flushing) revertTheme = preference.value;
    saveError.value = null;
    applyPreference(theme);

    if (!authenticated) return Promise.resolve();

    queuedTheme = theme;
    if (!flushing) {
        flushing = flushSaves().finally(() => {
            flushing = null;
        });
    }
    return flushing;
}

function clearSaveError() {
    saveError.value = null;
}

export function useTheme() {
    initTheme();

    return {
        preference,
        resolved,
        saveError,
        clearSaveError,
        setTheme,
    };
}

/**
 * Keep the theme in line with the account's saved setting across Inertia
 * SPA navigations, which (unlike a full page load) don't re-run
 * app.blade.php's bootstrap script. Call it with the shared `auth` prop on
 * the initial page and on every navigation.
 *
 * Same rule as a full page load: the account's saved theme wins over this
 * browser's localStorage. It is adopted whenever it *changes* from the last
 * value seen, e.g. logging in (guest -> account), switching users on a
 * shared machine, or a change made on another device. An unchanged value
 * is ignored, so stale props merged in by a partial reload can't undo a
 * choice the user just made (and saved) on this page.
 */
export function syncThemeFromServer(
    auth: Partial<PageProps['auth']> | null | undefined,
    { pageChanged = true }: { pageChanged?: boolean } = {},
) {
    initTheme();

    // No shared auth prop on this page at all: nothing to go on.
    if (auth === undefined) return;

    authenticated = !!auth?.user;
    // A save error is about the page it happened on; don't carry it to a
    // different page (but a reload of the same page keeps it).
    if (pageChanged) saveError.value = null;

    const serverTheme = isTheme(auth?.theme) ? auth.theme : null;
    if (serverTheme === lastServerTheme) return;
    lastServerTheme = serverTheme;

    // While this tab's own saves are still going out, the server value is
    // an intermediate one of ours (e.g. the first of two quick choices) and
    // the queued save is about to replace it, so keep the current choice.
    if (flushing) return;

    if (serverTheme && serverTheme !== preference.value) {
        applyPreference(serverTheme);
    }
}
