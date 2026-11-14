import { describe, it, expect, beforeEach, vi } from 'vitest';

// Shared `auth` page props as syncThemeFromServer() receives them.
const LOGGED_IN = { user: { id: 1 }, theme: null } as never;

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
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await setTheme('dark');

            expect(window.axios.patch).toHaveBeenCalledWith('/profile/theme', { theme: 'dark' });
        });

        it('does not call the server for a guest', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme } = useTheme();
            syncThemeFromServer({ user: null, theme: null } as never);

            await setTheme('dark');

            expect(window.axios.patch).not.toHaveBeenCalled();
        });

        it('reverts and reports an error if the server save fails', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            window.axios = {
                patch: vi.fn().mockRejectedValue(new Error('network error')),
            } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer, SAVE_ERROR_MESSAGE } = await freshTheme();
            const { setTheme, preference, saveError } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await expect(setTheme('dark')).resolves.toBeUndefined();

            // Back to the previous theme everywhere, so a reload (where the
            // server copy wins) doesn't silently flip it later.
            expect(preference.value).toBe('system');
            expect(localStorage.getItem('theme')).toBe('system');
            expect(document.documentElement.classList.contains('dark')).toBe(false);
            expect(saveError.value).toBe(SAVE_ERROR_MESSAGE);
        });

        it('clears the error on the next successful change', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            const patch = vi.fn().mockRejectedValueOnce(new Error('419')).mockResolvedValue({ status: 204 });
            window.axios = { patch } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, preference, saveError } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await setTheme('dark');
            await setTheme('dark');

            expect(preference.value).toBe('dark');
            expect(saveError.value).toBeNull();
        });

        it('does not revert a newer choice when an older save fails late', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            let rejectFirst: (e: Error) => void = () => {};
            const patch = vi
                .fn()
                .mockReturnValueOnce(new Promise((_, reject) => (rejectFirst = reject)))
                .mockResolvedValue({ status: 204 });
            window.axios = { patch } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, preference, saveError } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            const first = setTheme('dark');
            const second = setTheme('light');
            rejectFirst(new Error('network error'));
            await Promise.all([first, second]);

            expect(preference.value).toBe('light');
            expect(saveError.value).toBeNull();
            expect(patch).toHaveBeenLastCalledWith('/profile/theme', { theme: 'light' });
        });

        it('sends saves one at a time, skipping straight to the latest choice', async () => {
            mockMatchMedia(false);
            let resolveFirst: (v: unknown) => void = () => {};
            const patch = vi
                .fn()
                .mockReturnValueOnce(new Promise((resolve) => (resolveFirst = resolve)))
                .mockResolvedValue({ status: 204 });
            window.axios = { patch } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, preference } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            // e.g. arrow-keying Light -> Dark -> System quickly
            const done = setTheme('light');
            setTheme('dark');
            setTheme('system');
            expect(patch).toHaveBeenCalledTimes(1); // nothing else sent while one is in flight
            resolveFirst({ status: 204 });
            await done;

            expect(patch.mock.calls.map(([, body]) => body.theme)).toEqual(['light', 'system']);
            expect(preference.value).toBe('system');
        });

        it('reverts to the last successfully saved theme when the latest save fails', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            const patch = vi.fn().mockResolvedValueOnce({ status: 204 }).mockRejectedValue(new Error('419'));
            window.axios = { patch } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, preference } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await setTheme('dark');
            await setTheme('light');

            expect(preference.value).toBe('dark');
        });

        it('clears a save error on the next navigation', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            window.axios = {
                patch: vi.fn().mockRejectedValue(new Error('419')),
            } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, saveError } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await setTheme('dark');
            expect(saveError.value).not.toBeNull();

            syncThemeFromServer(LOGGED_IN);
            expect(saveError.value).toBeNull();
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

    describe('syncThemeFromServer', () => {
        it('adopts the account theme when this browser has no stored preference', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference } = useTheme();
            expect(preference.value).toBe('system');

            syncThemeFromServer({ user: { id: 1 }, theme: 'dark' } as never);

            expect(preference.value).toBe('dark');
            expect(localStorage.getItem('theme')).toBe('dark');
            expect(document.documentElement.classList.contains('dark')).toBe(true);
        });

        it('adopts the account theme over a local guest choice on login (same as a full reload)', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference, setTheme } = useTheme();
            syncThemeFromServer({ user: null, theme: null } as never);
            await setTheme('light'); // guest picks Light on /login

            syncThemeFromServer({ user: { id: 1 }, theme: 'dark' } as never);

            expect(preference.value).toBe('dark');
            expect(localStorage.getItem('theme')).toBe('dark');
        });

        it("adopts the next user's theme when users switch on a shared machine", async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'dark');
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference } = useTheme();
            syncThemeFromServer({ user: { id: 1 }, theme: 'dark' } as never);

            syncThemeFromServer({ user: null, theme: null } as never); // logout
            expect(preference.value).toBe('dark');
            syncThemeFromServer({ user: { id: 2 }, theme: 'light' } as never); // second user

            expect(preference.value).toBe('light');
        });

        it('keeps a save error when the same page reloads', async () => {
            mockMatchMedia(false);
            vi.spyOn(console, 'error').mockImplementation(() => {});
            window.axios = {
                patch: vi.fn().mockRejectedValue(new Error('419')),
            } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme, saveError } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            await setTheme('dark');
            syncThemeFromServer(LOGGED_IN, { pageChanged: false }); // e.g. a partial reload
            expect(saveError.value).not.toBeNull();

            syncThemeFromServer(LOGGED_IN, { pageChanged: true });
            expect(saveError.value).toBeNull();
        });

        it('ignores a page without a shared auth prop', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { setTheme } = useTheme();
            syncThemeFromServer(LOGGED_IN);

            syncThemeFromServer(undefined);
            await setTheme('dark');

            // Still treated as logged in, so the choice is saved.
            expect(window.axios.patch).toHaveBeenCalledWith('/profile/theme', { theme: 'dark' });
        });

        it('keeps a queued choice when a navigation brings an intermediate saved value', async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'light');
            let resolveFirst: (v: unknown) => void = () => {};
            const patch = vi
                .fn()
                .mockReturnValueOnce(new Promise((resolve) => (resolveFirst = resolve)))
                .mockResolvedValue({ status: 204 });
            window.axios = { patch } as unknown as typeof window.axios;
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference, setTheme } = useTheme();
            syncThemeFromServer({ user: { id: 1 }, theme: 'light' } as never);

            const done = setTheme('dark'); // PATCH 1 in flight
            setTheme('system'); // queued
            // A nav link's response carries the first save's value.
            syncThemeFromServer({ user: { id: 1 }, theme: 'dark' } as never);
            expect(preference.value).toBe('system');

            resolveFirst({ status: 204 });
            await done;
            expect(preference.value).toBe('system');
            expect(patch).toHaveBeenLastCalledWith('/profile/theme', { theme: 'system' });
        });

        it('ignores an unchanged (stale) server value after a local change', async () => {
            mockMatchMedia(false);
            document.documentElement.setAttribute('data-theme-pref', 'light');
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference, setTheme } = useTheme();
            syncThemeFromServer({ user: { id: 1 }, theme: 'light' } as never);

            await setTheme('dark');
            // e.g. a partial reload that merged in the old shared auth prop
            syncThemeFromServer({ user: { id: 1 }, theme: 'light' } as never);

            expect(preference.value).toBe('dark');
        });

        it('keeps the local preference when the account has no saved theme', async () => {
            mockMatchMedia(false);
            localStorage.setItem('theme', 'light');
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference } = useTheme();

            syncThemeFromServer({ user: { id: 1 }, theme: null } as never);

            expect(preference.value).toBe('light');
        });

        it('does nothing for a guest', async () => {
            mockMatchMedia(false);
            const { useTheme, syncThemeFromServer } = await freshTheme();
            const { preference } = useTheme();

            syncThemeFromServer({ user: null, theme: null } as never);

            expect(preference.value).toBe('system');
            expect(localStorage.getItem('theme')).toBeNull();
        });
    });
});
