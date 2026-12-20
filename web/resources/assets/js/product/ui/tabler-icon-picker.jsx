import { useEffect, useMemo, useState } from 'react';
import { IconCheck as Check, IconPalette as Palette, IconSearch as Search, IconSparkles as Sparkles, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from './button';
import { Dialog, DialogContent } from './dialog';
import { Input, Label, SearchField } from './input';

const FEATURED_ICONS = [
    'rocket', 'crown', 'sparkles', 'bolt', 'building', 'shield-check',
    'star', 'diamond', 'briefcase', 'users', 'flame', 'award',
    'layers-intersect', 'school', 'cpu', 'world', 'package', 'coin',
    'trophy', 'wand', 'heart', 'check', 'compass', 'chart-bar',
    'graduation-cap', 'video', 'microphone', 'book', 'brain', 'key',
];

const COLOR_SWATCHES = [
    '#FA5D19', // DemoBox orange
    '#18181B', // Ink
    '#4F46E5', // Indigo
    '#2563EB', // Blue
    '#059669', // Emerald
    '#0D9488', // Teal
    '#D97706', // Amber
    '#E11D48', // Rose
    '#7C3AED', // Violet
    '#64748B', // Slate
];

const DEFAULT_COLOR = '#FA5D19';
const PAGE_SIZE = 120;

const ALLOWED_TAGS = new Set(['path', 'circle', 'rect', 'line', 'polyline', 'polygon', 'ellipse']);
const ALLOWED_ATTRS = new Set(['d', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'width', 'height', 'x1', 'y1', 'x2', 'y2', 'points', 'transform']);

function escapeAttr(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function normalizeHex(raw) {
    const clean = String(raw || '').trim();
    return /^#[0-9a-fA-F]{6}$/.test(clean) ? clean.toUpperCase() : null;
}

/** Extracts `{ name, color }` metadata from a saved Tabler SVG (or legacy plain icon name). */
export function parsePlanIcon(value) {
    const raw = String(value || '').trim();
    if (!raw) return { name: '', color: DEFAULT_COLOR, isSvg: false };
    if (raw.startsWith('<svg')) {
        const nameMatch = raw.match(/data-tabler-icon="([a-z0-9-]+)"/i);
        const colorMatch = raw.match(/stroke="(#[0-9a-fA-F]{6})"/i);
        return {
            name: nameMatch ? nameMatch[1] : '',
            color: colorMatch ? colorMatch[1].toUpperCase() : DEFAULT_COLOR,
            isSvg: true,
        };
    }
    return { name: raw.replace(/^ti-/, ''), color: DEFAULT_COLOR, isSvg: false };
}

/** Builds a clean, self-contained, colorized Tabler SVG string stored directly in `plan.icon`. */
export function buildTablerSvg(name, nodes, color = DEFAULT_COLOR) {
    if (!Array.isArray(nodes) || nodes.length === 0) return '';
    const safeColor = normalizeHex(color) || DEFAULT_COLOR;
    const safeName = String(name || '').replace(/[^a-z0-9-]/gi, '');
    const inner = nodes
        .filter((n) => Array.isArray(n) && ALLOWED_TAGS.has(n[0]))
        .map(([tag, attrs]) => {
            const attrStr = Object.entries(attrs || {})
                .filter(([k]) => ALLOWED_ATTRS.has(k))
                .map(([k, v]) => `${k}="${escapeAttr(v)}"`)
                .join(' ');
            return `<${tag}${attrStr ? ` ${attrStr}` : ''}/>`;
        })
        .join('');
    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="${safeColor}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-tabler-icon="${safeName}">${inner}</svg>`;
}

/** Safely parses a saved SVG string into React elements (zero dangerouslySetInnerHTML). */
function parseSafeSvg(svgString) {
    if (!svgString || typeof svgString !== 'string' || !svgString.trim().startsWith('<svg')) {
        return null;
    }
    try {
        const doc = new DOMParser().parseFromString(svgString, 'image/svg+xml');
        const svg = doc.querySelector('svg');
        if (!svg || doc.querySelector('parsererror')) return null;
        const viewBox = svg.getAttribute('viewBox') || '0 0 24 24';
        const stroke = normalizeHex(svg.getAttribute('stroke')) || 'currentColor';
        const children = [];
        let idx = 0;
        for (const el of svg.children) {
            const tag = el.tagName.toLowerCase();
            if (!ALLOWED_TAGS.has(tag)) continue;
            const props = { key: idx++ };
            for (const attr of el.attributes) {
                if (ALLOWED_ATTRS.has(attr.name)) {
                    props[attr.name] = attr.value;
                }
            }
            children.push({ tag, props });
        }
        return { viewBox, stroke, children };
    } catch {
        return null;
    }
}

/** Renders a saved plan icon (colorized Tabler SVG) safely on admin & customer screens. */
export function PlanIcon({ icon, className = 'size-5', boxed = false }) {
    const parsed = useMemo(() => parseSafeSvg(icon), [icon]);
    if (!parsed) return null;

    const svgEl = (
        <svg
            viewBox={parsed.viewBox}
            fill="none"
            stroke={parsed.stroke}
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden
        >
            {parsed.children.map(({ tag: Tag, props }) => (
                <Tag {...props} />
            ))}
        </svg>
    );

    if (!boxed) return svgEl;

    const tint = parsed.stroke && parsed.stroke.startsWith('#') ? `${parsed.stroke}14` : undefined;
    return (
        <span
            className="grid size-9 shrink-0 place-items-center rounded-lg border border-hairline"
            style={tint ? { backgroundColor: tint } : undefined}
        >
            {svgEl}
        </span>
    );
}

function TablerNodePreview({ nodes, color, className = 'size-5' }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke={color}
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden
        >
            {nodes.map(([Tag, attrs], i) => (
                ALLOWED_TAGS.has(Tag) ? <Tag key={i} {...attrs} /> : null
            ))}
        </svg>
    );
}

let cachedNodesPromise = null;
function loadTablerNodes() {
    if (!cachedNodesPromise) {
        cachedNodesPromise = fetch('/assets/tabler-nodes-outline.json', { credentials: 'same-origin' })
            .then((res) => {
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                return res.json();
            })
            .catch(() => {
                cachedNodesPromise = null;
                return {};
            });
    }
    return cachedNodesPromise;
}

/**
 * Lazy-loaded picker for all 5,184 Tabler outline icons with live search and color selection.
 * Stores a clean self-contained colorized SVG in `value` so public/app pages have zero icon bundle cost.
 */
export function TablerIconPicker({ value, onChange, label, error }) {
    const [open, setOpen] = useState(false);
    const [nodesMap, setNodesMap] = useState(null);
    const [loading, setLoading] = useState(false);
    const [query, setQuery] = useState('');
    const [limit, setLimit] = useState(PAGE_SIZE);
    const [showCustomSvg, setShowCustomSvg] = useState(false);

    const parsed = useMemo(() => parsePlanIcon(value), [value]);
    const [color, setColor] = useState(parsed.color);

    useEffect(() => {
        if (parsed.color) setColor(parsed.color);
    }, [parsed.color]);

    useEffect(() => {
        if (!open || nodesMap) return;
        let cancelled = false;
        setLoading(true);
        loadTablerNodes()
            .then((map) => {
                if (!cancelled) setNodesMap(map);
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => { cancelled = true; };
    }, [open, nodesMap]);

    const allNames = useMemo(() => (nodesMap ? Object.keys(nodesMap) : []), [nodesMap]);

    const filteredNames = useMemo(() => {
        if (!nodesMap) return [];
        const q = query.trim().toLowerCase();
        if (!q) {
            const featured = FEATURED_ICONS.filter((n) => Boolean(nodesMap[n]));
            const featuredSet = new Set(featured);
            return [...featured, ...allNames.filter((n) => !featuredSet.has(n))];
        }
        const terms = q.split(/\s+/).filter(Boolean);
        return allNames.filter((name) => terms.every((t) => name.includes(t)));
    }, [nodesMap, allNames, query]);

    useEffect(() => {
        setLimit(PAGE_SIZE);
    }, [query]);

    const applyColor = (nextHex) => {
        setColor(nextHex);
        const valid = normalizeHex(nextHex);
        if (!valid || !value) return;
        if (parsed.name && nodesMap?.[parsed.name]) {
            onChange(buildTablerSvg(parsed.name, nodesMap[parsed.name], valid));
        } else if (String(value).trim().startsWith('<svg')) {
            const updated = String(value).replace(/stroke="[^"]*"/i, `stroke="${valid}"`);
            onChange(updated);
        }
    };

    const pickIcon = (name) => {
        if (!nodesMap?.[name]) return;
        const safeColor = normalizeHex(color) || DEFAULT_COLOR;
        onChange(buildTablerSvg(name, nodesMap[name], safeColor));
    };

    const visibleNames = filteredNames.slice(0, limit);
    const hasMore = filteredNames.length > limit;

    return (
        <div className="grid min-w-0 content-start gap-1.5">
            {label && <Label>{label}</Label>}
            <div className="flex items-center gap-2">
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    data-testid="plan-icon-picker-trigger"
                    className="flex h-9 min-w-0 flex-1 items-center gap-2.5 rounded-md border border-separator bg-surface px-3 text-left text-sm transition-colors hover:bg-fill-1/60 focus:outline-none focus-visible:border-label-3"
                >
                    {value && parsed.isSvg ? (
                        <PlanIcon icon={value} className="size-4 shrink-0" />
                    ) : (
                        <Sparkles className="size-4 shrink-0 text-label-3" aria-hidden />
                    )}
                    <span className={cn('min-w-0 flex-1 truncate', value ? 'text-label-1' : 'text-label-3')}>
                        {parsed.name || (value ? __('Custom SVG') : __('Choose a Tabler icon…'))}
                    </span>
                    {value && (
                        <span
                            className="size-3.5 shrink-0 rounded-full border border-hairline"
                            style={{ backgroundColor: normalizeHex(color) || DEFAULT_COLOR }}
                            aria-hidden
                        />
                    )}
                </button>
                {value && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        onClick={() => onChange('')}
                        aria-label={__('Remove icon')}
                    >
                        <X className="size-4" aria-hidden />
                    </Button>
                )}
            </div>
            <p className="text-xs text-muted-foreground">
                {__('Browse all 5,000+ Tabler icons and choose a color.')}
            </p>
            {error && <p className="text-xs text-destructive">{error}</p>}

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    title={__('Choose a Tabler icon')}
                    description={__('Select an icon and its color for this plan.')}
                    className="max-w-2xl"
                >
                    <div className="grid gap-4">
                        {/* Color selector + live preview */}
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-hairline bg-fill-1/40 p-3">
                            <div className="flex items-center gap-3">
                                <div
                                    className="grid size-10 shrink-0 place-items-center rounded-lg border border-hairline bg-surface"
                                    style={{ backgroundColor: `${normalizeHex(color) || DEFAULT_COLOR}14` }}
                                >
                                    {value && parsed.isSvg ? (
                                        <PlanIcon icon={value} className="size-5" />
                                    ) : (
                                        <Palette className="size-5 text-label-3" aria-hidden />
                                    )}
                                </div>
                                <div className="min-w-0">
                                    <p className="text-xs font-medium text-label-1">
                                        {parsed.name ? parsed.name : __('No icon selected')}
                                    </p>
                                    <p className="text-[11px] text-label-3">{__('Icon color')}</p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5">
                                {COLOR_SWATCHES.map((swatch) => {
                                    const active = (normalizeHex(color) || DEFAULT_COLOR) === swatch.toUpperCase();
                                    return (
                                        <button
                                            key={swatch}
                                            type="button"
                                            onClick={() => applyColor(swatch)}
                                            aria-label={swatch}
                                            className={cn(
                                                'grid size-6 place-items-center rounded-full border transition-transform hover:scale-110',
                                                active ? 'border-label-1 ring-2 ring-label-1/20' : 'border-black/10',
                                            )}
                                            style={{ backgroundColor: swatch }}
                                        >
                                            {active && <Check className="size-3.5 text-white" aria-hidden />}
                                        </button>
                                    );
                                })}
                                <label className="relative ml-1 flex h-7 cursor-pointer items-center gap-1.5 rounded-md border border-separator bg-surface px-2 text-xs">
                                    <input
                                        type="color"
                                        value={normalizeHex(color) || DEFAULT_COLOR}
                                        onChange={(e) => applyColor(e.target.value)}
                                        className="size-4 cursor-pointer border-0 bg-transparent p-0"
                                        aria-label={__('Custom color')}
                                    />
                                    <span className="font-mono text-[11px] uppercase text-label-2">
                                        {normalizeHex(color) || DEFAULT_COLOR}
                                    </span>
                                </label>
                            </div>
                        </div>

                        {/* Search */}
                        <div className="flex items-center gap-2">
                            <div className="flex-1">
                                <SearchField
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder={__('Search among 5,000+ icons (rocket, crown, shield, users…)')}
                                    aria-label={__('Search icons')}
                                    autoFocus
                                />
                            </div>
                            {nodesMap && (
                                <span className="shrink-0 text-xs tabular-nums text-label-3">
                                    {filteredNames.length.toLocaleString(document.documentElement.lang)}
                                </span>
                            )}
                        </div>

                        {/* Icons grid */}
                        {loading || !nodesMap ? (
                            <div className="flex h-64 items-center justify-center text-sm text-label-3">
                                <Search className="mr-2 size-4 animate-pulse" aria-hidden />
                                {__('Loading Tabler icons…')}
                            </div>
                        ) : visibleNames.length === 0 ? (
                            <div className="flex h-48 items-center justify-center text-sm text-label-3">
                                {__('No icon matches your search.')}
                            </div>
                        ) : (
                            <div className="chat-scroll max-h-72 overflow-y-auto rounded-lg border border-hairline p-2">
                                <div className="grid grid-cols-6 gap-1.5 sm:grid-cols-8">
                                    {visibleNames.map((name) => {
                                        const active = parsed.name === name;
                                        return (
                                            <button
                                                key={name}
                                                type="button"
                                                aria-label={name}
                                                onClick={() => pickIcon(name)}
                                                className={cn(
                                                    'flex flex-col items-center justify-center gap-1 rounded-md border p-2 transition-colors',
                                                    active
                                                        ? 'border-primary bg-primary/10'
                                                        : 'border-transparent hover:border-hairline hover:bg-fill-1',
                                                )}
                                            >
                                                <TablerNodePreview
                                                    nodes={nodesMap[name]}
                                                    color={normalizeHex(color) || DEFAULT_COLOR}
                                                    className="size-5"
                                                />
                                                <span className="w-full truncate text-center text-[10px] text-label-3">
                                                    {name}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                                {hasMore && (
                                    <div className="mt-2 flex justify-center">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setLimit((n) => n + PAGE_SIZE)}
                                        >
                                            {__('Show more (:remaining left)', { remaining: filteredNames.length - limit })}
                                        </Button>
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Optional raw SVG input + Done */}
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <button
                                type="button"
                                onClick={() => setShowCustomSvg((v) => !v)}
                                className="text-xs text-label-3 underline-offset-2 hover:text-label-1 hover:underline"
                            >
                                {showCustomSvg ? __('Hide custom SVG code') : __('Paste custom SVG code')}
                            </button>
                            <div className="flex items-center gap-2">
                                {value && (
                                    <Button type="button" variant="outline" size="sm" onClick={() => onChange('')}>
                                        {__('Clear')}
                                    </Button>
                                )}
                                <Button type="button" size="sm" onClick={() => setOpen(false)}>
                                    {__('Done')}
                                </Button>
                            </div>
                        </div>

                        {showCustomSvg && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="custom-svg-input">{__('Custom SVG')}</Label>
                                <Input
                                    id="custom-svg-input"
                                    value={value || ''}
                                    onChange={(e) => onChange(e.target.value)}
                                    placeholder="<svg viewBox=&quot;0 0 24 24&quot;>…</svg>"
                                    className="font-mono text-xs"
                                />
                            </div>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
