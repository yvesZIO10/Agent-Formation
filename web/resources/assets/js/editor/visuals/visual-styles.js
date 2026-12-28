/**
 * Visual Styles & Color Palettes for our Napkin-style SVG Visual Generation Engine.
 * Default style: `hand-drawn` (Whiteboard / Croquis main levée).
 */

export const VISUAL_STYLES = {
    'hand-drawn': {
        id: 'hand-drawn',
        name: 'Croquis main levée',
        description: 'Style Napkin tableau blanc à double tracé organique',
        roughness: 1.35,
        strokeWidth: 2.4,
        connectorWidth: 2.1,
        dashedConnectors: true,
        hatchFill: false,
        shadow: false,
        bgPattern: 'dots',
        bg: '#ffffff',
        cardBg: '#ffffff',
        text: '#1f2328',
        muted: '#57606a',
        ink: '#24292f',
        borderRadius: 18,
        titleFont: '"Segoe Print", "Comic Sans MS", "Bradley Hand", "Chalkboard SE", cursive, sans-serif',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '18',
    },
    marker: {
        id: 'marker',
        name: 'Marqueur pastel',
        description: 'Surlignages doux hachurés et contours à l’encre',
        roughness: 1.15,
        strokeWidth: 2.2,
        connectorWidth: 2.0,
        dashedConnectors: false,
        hatchFill: true,
        shadow: false,
        bgPattern: 'none',
        bg: '#fffdf9',
        cardBg: '#ffffff',
        text: '#1c1917',
        muted: '#57534e',
        ink: '#292524',
        borderRadius: 16,
        titleFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '2c',
    },
    clean: {
        id: 'clean',
        name: 'Deck épuré',
        description: 'Vecteurs nets, coins doux et hiérarchie moderne',
        roughness: 0,
        strokeWidth: 1.6,
        connectorWidth: 1.8,
        dashedConnectors: false,
        hatchFill: false,
        shadow: true,
        bgPattern: 'none',
        bg: '#ffffff',
        cardBg: '#ffffff',
        text: '#111827',
        muted: '#6b7280',
        ink: '#d1d5db',
        borderRadius: 14,
        titleFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '16',
    },
    editorial: {
        id: 'editorial',
        name: 'Éditorial ivoire',
        description: 'Papier ivoire chaleureux et titres éditoriaux',
        roughness: 0.45,
        strokeWidth: 1.7,
        connectorWidth: 1.7,
        dashedConnectors: false,
        hatchFill: false,
        shadow: false,
        bgPattern: 'none',
        bg: '#faf8f4',
        cardBg: '#ffffff',
        text: '#1c1917',
        muted: '#78716c',
        ink: '#44403c',
        borderRadius: 14,
        titleFont: 'var(--font-editorial, "Instrument Serif", Georgia, serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '1a',
    },
    blueprint: {
        id: 'blueprint',
        name: 'Blueprint',
        description: 'Plan d’architecture technique sur grille bleue',
        roughness: 0.35,
        strokeWidth: 1.7,
        connectorWidth: 1.7,
        dashedConnectors: true,
        hatchFill: false,
        shadow: false,
        bgPattern: 'grid',
        bg: '#0f294a',
        cardBg: '#143661',
        text: '#f0f7ff',
        muted: '#a5c8f0',
        ink: '#7dd3fc',
        borderRadius: 8,
        titleFont: 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '28',
    },
    dark: {
        id: 'dark',
        name: 'Nuit ardoise',
        description: 'Fond sombre contrasté pour présentations modernes',
        roughness: 0.5,
        strokeWidth: 1.9,
        connectorWidth: 1.8,
        dashedConnectors: false,
        hatchFill: false,
        shadow: false,
        bgPattern: 'dots',
        bg: '#141417',
        cardBg: '#1e1e24',
        text: '#f4f4f5',
        muted: '#a1a1aa',
        ink: '#52525b',
        borderRadius: 16,
        titleFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        bodyFont: 'var(--font-sans, Inter, system-ui, -apple-system, sans-serif)',
        tintAlpha: '26',
    },
};

export const VISUAL_PALETTES = {
    ink: {
        id: 'ink',
        name: 'Encre & Accent',
        colors: ['#24292f', '#fa5d19', '#2563eb', '#0d9488', '#7c3aed', '#d97706'],
    },
    brand: {
        id: 'brand',
        name: 'DemoBox',
        colors: ['#fa5d19', '#2563eb', '#16a34a', '#7c3aed', '#d97706', '#0891b2'],
    },
    ocean: {
        id: 'ocean',
        name: 'Océan',
        colors: ['#1d4ed8', '#0284c7', '#0d9488', '#4f46e5', '#0369a1', '#0891b2'],
    },
    warm: {
        id: 'warm',
        name: 'Terre & Ambre',
        colors: ['#d95d39', '#d97706', '#b45309', '#e11d48', '#ca8a04', '#9a3412'],
    },
    sage: {
        id: 'sage',
        name: 'Forêt sauge',
        colors: ['#15803d', '#0f766e', '#4d7c0f', '#047857', '#0d9488', '#65a30d'],
    },
    mono: {
        id: 'mono',
        name: 'Monochrome',
        colors: ['#18181b', '#3f3f46', '#52525b', '#27272a', '#71717a', '#18181b'],
    },
};

export const DEFAULT_VISUAL_STYLE = 'hand-drawn';
export const DEFAULT_VISUAL_PALETTE = 'ink';

export function getVisualStyle(id) {
    return VISUAL_STYLES[id] || VISUAL_STYLES[DEFAULT_VISUAL_STYLE];
}

export function getVisualPalette(id) {
    return VISUAL_PALETTES[id] || VISUAL_PALETTES[DEFAULT_VISUAL_PALETTE];
}

export function nodeAccentColor(palette, index, customColor = null) {
    if (customColor) return customColor;
    const colors = palette?.colors || VISUAL_PALETTES.ink.colors;
    return colors[Math.abs(index) % colors.length];
}
