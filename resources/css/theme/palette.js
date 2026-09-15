// Generates CSS-variable-backed color tokens for Tailwind so that existing
// utility classes (e.g. `text-gray-900`, `bg-indigo-600`) automatically adapt
// when `.dark` is applied to <html>, without touching every template.
//
// Each shade of each palette below is exposed as a CSS custom property
// (`--c-<name>-<shade>`) holding an "R G B" triplet. Tailwind's color value
// is `rgb(var(--c-<name>-<shade>) / <alpha-value>)`, which keeps opacity
// modifiers (e.g. `bg-gray-500/75`) working. `:root` holds the light values
// and `.dark` overrides them — see buildRootVars/buildDarkVars below.
import colors from 'tailwindcss/colors';

// Palettes actually used across resources/js and resources/views.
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
    'indigo',
    'violet',
    'purple',
    'rose',
];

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
            if (!colors[name]?.[shade]) continue;
            out[name][shade] = `rgb(var(${varName(name, shade)}) / <alpha-value>)`;
        }
    }
    return out;
}

// Dark-mode shade remap: full inversion for gray (used for page/text
// contrast everywhere), so `text-gray-900` becomes near-white and
// `border-gray-300` becomes a dark gray border.
const GRAY_DARK_MAP = {
    50: '950',
    100: '900',
    200: '800',
    300: '700',
    400: '600',
    500: '500',
    600: '400',
    700: '300',
    800: '200',
    900: '100',
    950: '50',
};

// Other palettes only swap the tint/deep ends (50<->950, 100<->900,
// 200<->800). Mid shades (300-700) stay put so accent buttons
// (`bg-indigo-600 text-white`) and badges keep their contrast, while tinted
// backgrounds (`bg-green-100 text-green-800`) become dark-tinted.
const COLOR_DARK_MAP = {
    50: '950',
    100: '900',
    200: '800',
    300: '300',
    400: '400',
    500: '500',
    600: '600',
    700: '700',
    800: '200',
    900: '100',
    950: '50',
};

// Semantic tokens layered on top of the palettes above.
const SEMANTIC_LIGHT = {
    surface: '#ffffff',
    canvas: colors.gray['100'],
};
const SEMANTIC_DARK = {
    surface: colors.gray['900'],
    canvas: colors.gray['950'],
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
            const hex = colors[name]?.[shade];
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
            const hex = colors[name]?.[sourceShade];
            if (!hex) continue;
            vars[varName(name, shade)] = hexToRgbTriplet(hex);
        }
    }
    for (const [name, hex] of Object.entries(SEMANTIC_DARK)) {
        vars[semanticVarName(name)] = hexToRgbTriplet(hex);
    }
    return vars;
}
