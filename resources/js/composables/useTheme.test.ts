import { describe, it, expect, beforeEach, vi } from 'vitest';

// `usePage()` needs a live Inertia app context; mock it with a mutable object
// so individual tests can flip between "guest" and "logged in" by writing to
// `pageState.props.auth.user`.
const { pageState } = vi.hoisted(() => ({
    pageState: { props: { auth: { user: null as null | { id: number } } } },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => pageState,
}));

type MediaQueryMock = {
    matches: boolean;
    addEventListener: (type: string, cb: (e: { matches: boolean }) => void) => void;
    removeEventListener: (type: string, cb: (e: { matches: boolean }) => void) => void;
    trigger: (matches: boolean) => void;
};

function mockMatchMedia(initialMatches: boolean): MediaQueryMock {
    const listeners: Array<(e: { matches: boolean }) => void> = [];
    const mql: MediaQueryMock = {
        matches: initialMatches,
        addEventListener: (_type, cb) => listeners.push(cb),
        removeEventListener: (_type, cb) => {
            const i = listeners.indexOf(cb);
            if (i !== -1) listeners.splice(i, 1);
        },
        trigger: (matches) => {
            mql.matches = matches;
            listeners.forEach((cb) => cb({ matches }));
        },
    };
    window.matchMedia = vi.fn().mockReturnValue(mql) as unknown as typeof window.matchMedia;
    return mql;
}

/**
 * `useTheme` keeps module-level singleton state (the theme applies to the
 * whole document, not one component), so each test needs a fresh module
 * instance — otherwise state from a previous test leaks in.
 */
async function freshTheme() {
    vi.resetModules();
    return await import('./useTheme');
}

describe('useTheme', () => {
    beforeEach(() => {
        document.documentElement.className = '';
        document.documentElement.removeAttribute('data-theme-pref');
        localStorage.clear();
        pageState.props.auth.user = null;
        (globalThis as unknown as { route: ReturnType<typeof vi.fn> }).route = vi
            .fn()
            .mockReturnValue('/profile/theme');
        window.axios = { patch: vi.fn().mockResolvedValue({ status: 204 }) } as unknown as typeof window.axios;
    });

    describe('initial resolution order', () => {
        it('prefers the server-rendered data-theme-pref over localStorage', async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'dark');
            localStorage.setItem('theme', 'light');

            const { useTheme } = await freshTheme();
            const { preference, resolved } = useTheme();

            expect(preference.value).toBe('dark');
            expect(resolved.value).toBe('dark');
            expect(document.documentElement.classList.contains('dark')).toBe(true);
        });

        it('falls back to localStorage when there is no server preference', async () => {
            mockMatchMedia(false);
            localStorage.setItem('theme', 'dark');

            const { useTheme } = await freshTheme();
            const { preference } = useTheme();

            expect(preference.value).toBe('dark');
        });

        it('defaults to system when nothing is stored', async () => {
            mockMatchMedia(true);

            const { useTheme } = await freshTheme();
            const { preference, resolved } = useTheme();

            expect(preference.value).toBe('system');
            expect(resolved.value).toBe('dark');
        });

        it('ignores a garbage localStorage value and falls back to system', async () => {
            mockMatchMedia(false);
            localStorage.setItem('theme', 'not-a-theme');

            const { useTheme } = await freshTheme();
            const { preference } = useTheme();

            expect(preference.value).toBe('system');
        });
    });

    describe('DOM class application', () => {
        it('adds the dark class when resolved theme is dark', async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'dark');

            const { useTheme } = await freshTheme();
            useTheme();

            expect(document.documentElement.classList.contains('dark')).toBe(true);
        });

        it('does not add the dark class for light', async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'light');

            const { useTheme } = await freshTheme();
            useTheme();

            expect(document.documentElement.classList.contains('dark')).toBe(false);
        });

        it('follows the OS setting live while on system', async () => {
            const mql = mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'system');

            const { useTheme } = await freshTheme();
            useTheme();

            expect(document.documentElement.classList.contains('dark')).toBe(false);

            mql.trigger(true);
            expect(document.documentElement.classList.contains('dark')).toBe(true);

            mql.trigger(false);
            expect(document.documentElement.classList.contains('dark')).toBe(false);
        });

        it('stops reacting to OS changes once switched off system', async () => {
            const mql = mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'system');

            const { useTheme } = await freshTheme();
            const { setTheme } = useTheme();

            await setTheme('light');
            mql.trigger(true);

            // Still light: the OS-change listener only re-applies while
            // preference is 'system'.
            expect(document.documentElement.classList.contains('dark')).toBe(false);
        });
    });

    describe('setTheme', () => {
        it('updates the ref, localStorage, and the DOM class', async () => {
            mockMatchMedia(false);
            const { useTheme } = await freshTheme();
            const { preference, setTheme } = useTheme();

            await setTheme('dark');

            expect(preference.value).toBe('dark');
            expect(localStorage.getItem('theme')).toBe('dark');
            expect(document.documentElement.classList.contains('dark')).toBe(true);
        });

        it('persists the preference to the server for a logged-in user', async () => {
            mockMatchMedia(false);
            pageState.props.auth.user = { id: 1 };
            const { useTheme } = await freshTheme();
            const { setTheme } = useTheme();

            await setTheme('dark');

            expect(window.axios.patch).toHaveBeenCalledWith('/profile/theme', { theme: 'dark' });
        });

        it('does not call the server for a guest', async () => {
            mockMatchMedia(false);
            pageState.props.auth.user = null;
            const { useTheme } = await freshTheme();
            const { setTheme } = useTheme();

            await setTheme('dark');

            expect(window.axios.patch).not.toHaveBeenCalled();
        });

        it('does not throw if the server save fails', async () => {
            mockMatchMedia(false);
            pageState.props.auth.user = { id: 1 };
            window.axios = {
                patch: vi.fn().mockRejectedValue(new Error('network error')),
            } as unknown as typeof window.axios;
            const { useTheme } = await freshTheme();
            const { setTheme, preference } = useTheme();

            await expect(setTheme('dark')).resolves.toBeUndefined();
            // The local theme still applied even though the save failed.
            expect(preference.value).toBe('dark');
        });
    });

    describe('localStorage unavailable', () => {
        it('still applies the theme in-memory when storage throws', async () => {
            mockMatchMedia(false);
            const original = localStorage.setItem.bind(localStorage);
            vi.spyOn(localStorage, 'setItem').mockImplementation(() => {
                throw new Error('quota exceeded');
            });

            const { useTheme } = await freshTheme();
            const { setTheme, preference } = useTheme();

            await expect(setTheme('dark')).resolves.toBeUndefined();
            expect(preference.value).toBe('dark');
            expect(document.documentElement.classList.contains('dark')).toBe(true);

            localStorage.setItem = original;
        });
    });

    describe('syncThemeFromServerOnFirstVisit', () => {
        it('adopts the server theme when this browser has no stored preference', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServerOnFirstVisit } = await freshTheme();
            const { preference } = useTheme();
            expect(preference.value).toBe('system');

            syncThemeFromServerOnFirstVisit('dark');

            expect(preference.value).toBe('dark');
            expect(localStorage.getItem('theme')).toBe('dark');
            expect(document.documentElement.classList.contains('dark')).toBe(true);
        });

        it('does nothing once a preference is already stored locally', async () => {
            mockMatchMedia(false);
            localStorage.setItem('theme', 'light');
            const { useTheme, syncThemeFromServerOnFirstVisit } = await freshTheme();
            const { preference } = useTheme();
            expect(preference.value).toBe('light');

            syncThemeFromServerOnFirstVisit('dark');

            expect(preference.value).toBe('light');
        });

        it('does nothing when there is no server theme (guest)', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServerOnFirstVisit } = await freshTheme();
            const { preference } = useTheme();

            syncThemeFromServerOnFirstVisit(null);

            expect(preference.value).toBe('system');
            expect(localStorage.getItem('theme')).toBeNull();
        });
    });
});
