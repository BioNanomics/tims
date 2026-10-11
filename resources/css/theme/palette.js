// Generates CSS-variable-backed color tokens for Tailwind so that existing
// utility classes (e.g. `text-gray-900`, `bg-brand-600`) automatically adapt
// when `.dark` is applied to <html>, without touching every template.
//
// Each shade of each palette below is exposed as a CSS custom property
// (`--c-<name>-<shade>`) holding an "R G B" triplet. Tailwind's color value
// is `rgb(var(--c-<name>-<shade>) / <alpha-value>)`, which keeps opacity
// modifiers (e.g. `bg-gray-500/75`) working. `:root` holds the light values
// and `.dark` overrides them — see buildRootVars/buildDarkVars below.
import colors from 'tailwindcss/colors';

// Palettes actually used across resources/js and resources/views. Each name
// maps to the identically-named tailwindcss/colors palette UNLESS overridden
// in PALETTE_SOURCES below — e.g. `brand` currently pulls its hex values
// from `blue`. This keeps the generated token name (used in class names
// like `bg-brand-600`) decoupled from which literal hue backs it today, so
// a future rebrand is a one-line change here instead of another codemod.
export const PALETTES = [
    'gray',
    'red',
    'orange',
    'amber',
    'yellow',
    'emerald',
    'green',
    'teal',
    'cyan',
    'blue',
    'brand',
    'violet',
    'purple',
    'rose',
];

// Palette name -> tailwindcss/colors source palette, when it differs from
// the palette's own name.
const PALETTE_SOURCES = {
    brand: 'blue',
};

function sourceColors(name) {
    return colors[PALETTE_SOURCES[name] ?? name];
}

const SHADES = ['50', '100', '200', '300', '400', '500', '600', '700', '800', '900', '950'];

function hexToRgbTriplet(hex) {
    const value = hex.replace('#', '');
    const bigint = parseInt(value, 16);
    const r = (bigint >> 16) & 255;
    const g = (bigint >> 8) & 255;
    const b = bigint & 255;
    return `${r} ${g} ${b}`;
}

export function varName(name, shade) {
    return `--c-${name}-${shade}`;
}

// Tailwind `theme.extend.colors` value for each palette shade.
export function buildTailwindColors() {
    const out = {};
    for (const name of PALETTES) {
        out[name] = {};
        for (const shade of SHADES) {
            if (!sourceColors(name)?.[shade]) continue;
            out[name][shade] = `rgb(var(${varName(name, shade)}) / <alpha-value>)`;
        }
    }
    return out;
}

// Dark-mode shade remap: inverted for gray (used for page/text contrast
// everywhere), so `text-gray-900` becomes near-white and `border-gray-300`
// becomes a visible gray border. Shifted one shade lighter than a strict
// inversion (50->900 rather than 50->950, 500->400 rather than 500->500,
// etc.) — a pure inversion pulls backgrounds all the way to near-black and
// leaves secondary text/borders at the same shade as light mode, which
// reads as low-contrast/dim on a lot of screens. This keeps the same
// light-on-dark direction but avoids the extreme ends.
const GRAY_DARK_MAP = {
    50: '900',
    100: '800',
    200: '700',
    300: '600',
    400: '500',
    500: '400',
    600: '300',
    700: '200',
    800: '100',
    900: '50',
    950: '50',
};

// Other palettes only swap the tint end (50<->900, 100<->800, 200<->700) and
// brighten 700. Mid shades (300-600) stay put so accent buttons (`bg-brand-600
// text-white`) keep their contrast, and the deep end (800/900/950) used for
// badge text stays as-is — already light and legible. The background end is
// brightened for the same reason as GRAY_DARK_MAP above: a tinted badge
// background (e.g. `bg-green-100`) landing on near-black was too dark to
// read as a distinct color next to the also-near-black page background.
//
// 700 is brightened too (WCAG AA fix): it's the standard shade for plain
// colored text (alert copy, inline status text — e.g. `text-red-700`) and
// for `bg-X-50 text-X-700` badges/pills. Left unchanged, that text/badge
// pattern measures ~1.5-2.2:1 against our dark surface (fails badly; needs
// 4.5:1) because a shade tuned to sit on a *white* background reads poorly
// on a *dark* one. The only other real use of 700 is a handful of
// `hover:`/`active:` button-press fills (which need 700 to stay dark, not
// brighten) — those are pinned back to 600 explicitly with a `dark:` class
// at each call site rather than kept stable here, since text/badge usage of
// 700 vastly outnumbers button-fill usage.
const COLOR_DARK_MAP = {
    50: '900',
    100: '800',
    200: '700',
    300: '300',
    400: '400',
    500: '500',
    600: '600',
    700: '300',
    800: '200',
    900: '100',
    950: '50',
};

// WCAG AA fill fix: shade 600 is the standard button fill (`bg-X-600
// text-white`), but for these hues Tailwind's 600 only reaches ~2.9-3.8:1
// against white text (needs 4.5:1). Shift them one shade deeper — 600 takes
// the 700 hex (>=4.9:1 with white) in both themes, and in light mode 700
// takes the 800 hex so `hover:bg-X-700` still reads as a press. Dark mode's
// 700 keeps its COLOR_DARK_MAP brightening (it's the text shade there).
const FILL_SHIFTED_PALETTES = ['green', 'emerald', 'teal', 'cyan', 'orange', 'amber', 'yellow'];
const FILL_SHIFT_LIGHT = { 600: '700', 700: '800' };
const FILL_SHIFT_DARK = { 600: '700' };

// WCAG AA: Tailwind's gray-500 (#6b7280) is 4.83:1 on white but only
// 4.39:1 on gray-100 (the canvas, hover rows, filter bars) and ~4.4:1 on
// the 50-shade tinted panels. This slightly deeper gray clears 4.89:1 on
// all of them while reading as the same secondary-text gray.
const LIGHT_HEX_OVERRIDES = {
    gray: { 500: '#636b78' },
};

// Semantic tokens layered on top of the palettes above. Lighter charcoal
// rather than near-black, matching the brighter gray scale above.
//
// `link` exists for a specific WCAG AA problem: `brand-600` is the primary
// button fill (`bg-brand-600 text-white`), which must stay unchanged in dark
// mode or every button's white-text contrast breaks. But that same shade,
// used as plain TEXT (a link, an icon-only action button) sits directly on
// our dark surface and measures only ~2.8:1 there (needs 4.5:1) — a shade
// tuned for a white background reads poorly on a dark one. `link` is that
// same brand blue for text purposes: identical to brand-600 in light mode,
// brighter (brand-400) in dark mode. Use `text-link` wherever brand-600 is
// link/icon-action TEXT; leave `bg-brand-600`/`text-brand-600` as-is for
// actual buttons, badges, and the checkbox/radio accent-color trick (which
// needs the deeper shade to stay a solid checked-fill, not text contrast).
const SEMANTIC_LIGHT = {
    surface: '#ffffff',
    canvas: colors.gray['100'],
    link: sourceColors('brand')['600'],
};
const SEMANTIC_DARK = {
    surface: colors.gray['800'],
    canvas: colors.gray['900'],
    link: sourceColors('brand')['400'],
};

export const SEMANTIC_NAMES = Object.keys(SEMANTIC_LIGHT);

// `--c-surface` / `--c-canvas` (no shade suffix).
export function semanticVarName(name) {
    return `--c-${name}`;
}

export function buildRootVars() {
    const vars = {};
    for (const name of PALETTES) {
        const shift = FILL_SHIFTED_PALETTES.includes(name) ? FILL_SHIFT_LIGHT : {};
        for (const shade of SHADES) {
            const hex = LIGHT_HEX_OVERRIDES[name]?.[shade] ?? sourceColors(name)?.[shift[shade] ?? shade];
            if (!hex) continue;
            vars[varName(name, shade)] = hexToRgbTriplet(hex);
        }
    }
    for (const [name, hex] of Object.entries(SEMANTIC_LIGHT)) {
        vars[semanticVarName(name)] = hexToRgbTriplet(hex);
    }
    return vars;
}

export function buildDarkVars() {
    const vars = {};
    for (const name of PALETTES) {
        const map = name === 'gray' ? GRAY_DARK_MAP : COLOR_DARK_MAP;
        const shift = FILL_SHIFTED_PALETTES.includes(name) ? FILL_SHIFT_DARK : {};
        for (const shade of SHADES) {
            const sourceShade = shift[shade] ?? map[shade] ?? shade;
            const hex = sourceColors(name)?.[sourceShade];
            if (!hex) continue;
            vars[varName(name, shade)] = hexToRgbTriplet(hex);
        }
    }
    for (const [name, hex] of Object.entries(SEMANTIC_DARK)) {
        vars[semanticVarName(name)] = hexToRgbTriplet(hex);
    }
    return vars;
}
