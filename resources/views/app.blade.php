<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme-pref="{{ data_get(auth()->user()?->settings, 'theme', '') }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="color-scheme" content="light dark">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        <!-- Icons -->
        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        <!-- Theme: applied before first paint to avoid a light/dark flash.
             Preference order: server-saved setting > localStorage > system. -->
        <script>
            (function () {
                try {
                    var root = document.documentElement;
                    var server = root.getAttribute('data-theme-pref');
                    var pref = server || localStorage.getItem('theme') || 'system';
                    var resolved = pref === 'system'
                        ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                        : pref;

                    if (resolved === 'dark') {
                        root.classList.add('dark');
                    }
                } catch (e) {
                    // localStorage/matchMedia unavailable (e.g. private mode) — fall back to light.
                }
            })();
        </script>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.ts', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
