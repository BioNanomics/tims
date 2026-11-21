import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';
import plugin from 'tailwindcss/plugin';
import {
    buildTailwindColors,
    buildRootVars,
    buildDarkVars,
    semanticVarName,
    SEMANTIC_NAMES,
} from './resources/css/theme/palette.js';

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: 'class',
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],
            },
            colors: {
                ...buildTailwindColors(),
                // Semantic tokens: `surface` replaces literal `bg-white` for
                // panels/cards, `canvas` replaces the page background.
                ...Object.fromEntries(
                    SEMANTIC_NAMES.map((name) => [
                        name,
                        `rgb(var(${semanticVarName(name)}) / <alpha-value>)`,
                    ]),
                ),
            },
            ringOffsetColor: {
                DEFAULT: `rgb(var(${semanticVarName('surface')}) / <alpha-value>)`,
            },
        },
    },

    plugins: [
        forms,
        plugin(({ addBase }) => {
            const toDeclarations = (vars) =>
                Object.fromEntries(Object.entries(vars).map(([key, value]) => [key, value]));

            addBase({
                // Pin the light scheme explicitly. The <meta name="color-scheme"
                // content="light dark"> in app.blade.php otherwise lets the
                // browser follow the OS: with the app on Light but the OS on
                // dark, unstyled input text renders white (dark-scheme
                // fieldtext) on the forms plugin's white background.
                // `.dark` below comes later and overrides this.
                ':root': {
                    'color-scheme': 'light',
                    ...toDeclarations(buildRootVars()),
                },
                '.dark': {
                    'color-scheme': 'dark',
                    ...toDeclarations(buildDarkVars()),
                },
                // Escape hatch for content that must stay light-on-white
                // regardless of theme (e.g. a QR code, which needs strong
                // contrast to stay scannable): pins every palette and
                // semantic variable back to its light value for the subtree.
                // Listed after `.dark` so it wins on the same element too.
                '.theme-static-light': {
                    'color-scheme': 'light',
                    ...toDeclarations(buildRootVars()),
                },
            });
        }),
    ],
};
