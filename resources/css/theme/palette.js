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

// Other palettes only swap the tint end (50<->900, 100<->800, 200<->700).
// Mid shades (300-700) stay put so accent buttons (`bg-indigo-600
// text-white`) keep their contrast, and the deep end (800/900/950) used for
// badge text stays as-is — already light and legible. Only the background
// end is brightened, for the same reason as GRAY_DARK_MAP above: a tinted
// badge background (e.g. `bg-green-100`) landing on near-black was too dark
// to read as a distinct color next to the also-near-black page background.
const COLOR_DARK_MAP = {
    50: '900',
    100: '800',
    200: '700',
    300: '300',
    400: '400',
    500: '500',
    600: '600',
    700: '700',
    800: '200',
    900: '100',
    950: '50',
};

// Semantic tokens layered on top of the palettes above. Lighter charcoal
// rather than near-black, matching the brighter gray scale above.
const SEMANTIC_LIGHT = {
    surface: '#ffffff',
    canvas: colors.gray['100'],
};
const SEMANTIC_DARK = {
    surface: colors.gray['800'],
    canvas: colors.gray['900'],
};

export const SEMANTIC_NAMES = Object.keys(SEMANTIC_LIGHT);

// `--c-surface` / `--c-canvas` (no shade suffix).
export function semanticVarName(name) {
    return `--c-${name}`;
}

export function buildRootVars() {
    const vars = {};
    for (const name of PALETTES) {
        for (const shade of SHADES) {
            const hex = sourceColors(name)?.[shade];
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
        for (const shade of SHADES) {
            const sourceShade = map[shade] ?? shade;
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
