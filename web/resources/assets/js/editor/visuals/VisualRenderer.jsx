import { useMemo, useRef, useState } from 'react';
import { IconPalette as Palette, IconPlus as Plus, IconSearch as Search, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../../product/lib/ui.js';
import { VISUAL_ICONS, searchVisualIcons } from './visual-icons.js';
import { compileVisualScene } from './visual-layouts.js';
import { useAppDarkMode } from './use-app-dark-mode.js';
import { makeVisualItemId } from './visual-spec.js';
import { computeNodeInternals, renderVisualSvgString } from './visual-svg.js';
import { BRAND_KIT_PALETTE_ID } from './visual-brand-kit.js';
import { ELEMENT_COLOR_SWATCHES } from '../slide-deck.js';

export { renderVisualSvgString };

/** Render a 24×24 vector icon inside an SVG group positioned at (x, y) with given size & color. */
function SvgIcon({ iconKey, x, y, size = 28, color = '#18181b', strokeWidth = 1.9 }) {
    const def = VISUAL_ICONS[iconKey] || VISUAL_ICONS.sparkles;
    const scale = size / 24;
    return (
        <g transform={`translate(${x}, ${y}) scale(${scale})`}>
            {def.paths.map((d, i) => (
                <path
                    key={i}
                    d={d}
                    fill="none"
                    stroke={color}
                    strokeWidth={strokeWidth}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            ))}
        </g>
    );
}

/** Download the visual as a clean vector `.svg` file. */
export function exportVisualAsSvg(spec, { transparentBg = false, filename = 'schema-visuel' } = {}) {
    const svg = renderVisualSvgString(spec, { transparentBg, fitContent: true });
    const blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${String(filename || 'schema-visuel').replace(/[\\/:*?"<>|]+/g, ' ').trim()}.svg`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** Render & download the visual as a crisp HD `.png` file (`scale = 2` or `3`, optional transparent background). */
export async function exportVisualAsPng(spec, { scale = 2, transparentBg = false, filename = 'schema-visuel' } = {}) {
    const scene = compileVisualScene(spec);
    const svg = renderVisualSvgString(spec, { transparentBg, fitContent: true });
    const widthMatch = svg.match(/\bwidth="(\d+(?:\.\d+)?)"/);
    const heightMatch = svg.match(/\bheight="(\d+(?:\.\d+)?)"/);
    const outW = widthMatch ? Number(widthMatch[1]) : scene.width;
    const outH = heightMatch ? Number(heightMatch[1]) : scene.height;
    const blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    try {
        const img = await new Promise((resolve, reject) => {
            const el = new Image();
            el.onload = () => resolve(el);
            el.onerror = reject;
            el.src = url;
        });
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(outW * scale);
        canvas.height = Math.round(outH * scale);
        const ctx = canvas.getContext('2d');
        ctx.scale(scale, scale);
        ctx.drawImage(img, 0, 0, outW, outH);
        const pngUrl = canvas.toDataURL('image/png');
        const a = document.createElement('a');
        a.href = pngUrl;
        a.download = `${String(filename || 'schema-visuel').replace(/[\\/:*?"<>|]+/g, ' ').trim()}.png`;
        a.click();
    } finally {
        URL.revokeObjectURL(url);
    }
}

/**
 * Pure multi-layer SVG renderer for our Napkin-like Visual Engine.
 * Supports read-only thumbnails/prints AND interactive direct editing (inline text, icon swap, node color, add/delete).
 */
export function VisualRenderer({
    spec,
    interactive = false,
    onChange = null,
    className = '',
    transparentBg = false,
    darkUi = null,
}) {
    const appDark = useAppDarkMode();
    const resolvedDarkUi = darkUi === null ? appDark : Boolean(darkUi);
    const scene = useMemo(() => compileVisualScene(spec, { darkUi: resolvedDarkUi }), [spec, resolvedDarkUi]);
    const [selectedItemIdx, setSelectedItemIdx] = useState(null);
    const [editingTitle, setEditingTitle] = useState(false);
    const [iconPickerOpen, setIconPickerOpen] = useState(false);
    const [iconQuery, setIconQuery] = useState('');
    const uidRef = useRef(`vsvg_${Math.random().toString(36).slice(2, 8)}`);
    const uid = uidRef.current;

    const { width, height, style, titleLines, nodes, connectors, decorations, spec: normSpec } = scene;
    const selectedItem = selectedItemIdx !== null ? normSpec.items[selectedItemIdx] : null;
    const filteredIcons = useMemo(() => searchVisualIcons(iconQuery).slice(0, 24), [iconQuery]);

    const patchSpec = (patch) => {
        onChange?.({ ...normSpec, ...patch });
    };

    const patchItem = (idx, patch) => {
        const nextItems = normSpec.items.map((it, i) => (i === idx ? { ...it, ...patch } : it));
        patchSpec({ items: nextItems });
    };

    const addItem = () => {
        if (normSpec.items.length >= 8) return;
        const nextIdx = normSpec.items.length;
        const nextItems = [
            ...normSpec.items,
            {
                id: makeVisualItemId(),
                label: `${__('Step')} ${nextIdx + 1}`,
                description: __('Add a short detail…'),
                icon: 'sparkles',
                metric: String(nextIdx + 1),
                color: null,
            },
        ];
        patchSpec({ items: nextItems });
        setSelectedItemIdx(nextIdx);
    };

    const removeItem = (idx) => {
        if (normSpec.items.length <= 2) return;
        const nextItems = normSpec.items.filter((_, i) => i !== idx);
        patchSpec({ items: nextItems });
        setSelectedItemIdx(null);
        setIconPickerOpen(false);
    };

    return (
        <div
            className={cn('relative w-full select-none', className)}
            onClick={() => {
                if (interactive) {
                    setSelectedItemIdx(null);
                    setEditingTitle(false);
                    setIconPickerOpen(false);
                }
            }}
            data-testid="visual-svg-renderer"
        >
            <svg
                xmlns="http://www.w3.org/2000/svg"
                viewBox={`0 0 ${width} ${height}`}
                className="block h-auto w-full overflow-visible"
            >
                <defs>
                    {!transparentBg && style.bgPattern === 'dots' && (
                        <pattern id={`${uid}_dots`} width="22" height="22" patternUnits="userSpaceOnUse">
                            <circle cx="2" cy="2" r="1.15" fill={(style.id === 'dark' || resolvedDarkUi) ? '#ffffff14' : '#00000012'} />
                        </pattern>
                    )}
                    {!transparentBg && style.bgPattern === 'grid' && (
                        <pattern id={`${uid}_grid`} width="28" height="28" patternUnits="userSpaceOnUse">
                            <path d="M 28 0 L 0 0 0 28" fill="none" stroke="#7dd3fc20" strokeWidth="1" />
                        </pattern>
                    )}
                    {style.shadow && (
                        <filter id={`${uid}_sh`} x="-8%" y="-8%" width="116%" height="120%">
                            <feDropShadow dx="0" dy="4" stdDeviation="6" floodColor="#0f172a" floodOpacity="0.08" />
                        </filter>
                    )}
                </defs>

                {/* Layer 1: Background & Pattern */}
                {!transparentBg && (
                    <>
                        <rect x="0" y="0" width={width} height={height} rx="16" fill={style.bg} />
                        {style.bgPattern === 'dots' && (
                            <rect x="0" y="0" width={width} height={height} rx="16" fill={`url(#${uid}_dots)`} />
                        )}
                        {style.bgPattern === 'grid' && (
                            <rect x="0" y="0" width={width} height={height} rx="16" fill={`url(#${uid}_grid)`} />
                        )}
                    </>
                )}

                {/* Layer 2: Title & Subtitle */}
                <g
                    className={interactive ? 'cursor-pointer' : undefined}
                    onClick={(e) => {
                        if (!interactive) return;
                        e.stopPropagation();
                        setSelectedItemIdx(null);
                        setEditingTitle(true);
                    }}
                >
                    {titleLines.map((ln, idx) => (
                        <text
                            key={idx}
                            x={width / 2}
                            y={48 + idx * 36}
                            textAnchor="middle"
                            fill={style.text}
                            fontFamily={style.titleFont}
                            fontSize="29"
                            fontWeight="700"
                        >
                            {ln}
                        </text>
                    ))}
                    {normSpec.subtitle && (
                        <text
                            x={width / 2}
                            y={48 + titleLines.length * 36 + 2}
                            textAnchor="middle"
                            fill={style.muted}
                            fontFamily={style.bodyFont}
                            fontSize="16"
                            fontWeight="400"
                        >
                            {normSpec.subtitle}
                        </text>
                    )}
                </g>

                {/* Layer 3: Decorations & Axes */}
                {decorations.map((d) => (
                    d.type === 'circle' ? (
                        <circle
                            key={d.id}
                            cx={d.cx}
                            cy={d.cy}
                            r={d.r}
                            fill={d.fill}
                            stroke={d.stroke}
                            strokeWidth={d.strokeWidth}
                        />
                    ) : (
                        <path
                            key={d.id}
                            d={d.d}
                            fill="none"
                            stroke={d.stroke}
                            strokeWidth={d.strokeWidth}
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            strokeDasharray={d.dashed ? '6 6' : undefined}
                        />
                    )
                ))}

                {/* Layer 4: Connectors */}
                {connectors.map((c) => (
                    <g key={c.id}>
                        <path
                            d={c.path}
                            fill="none"
                            stroke={c.color}
                            strokeWidth={c.strokeWidth}
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            strokeDasharray={c.dashed ? '6 6' : undefined}
                        />
                        {c.arrowPath && (
                            <path
                                d={c.arrowPath}
                                fill="none"
                                stroke={c.color}
                                strokeWidth={c.strokeWidth}
                                strokeLinecap="round"
                                strokeLinejoin="round"
                            />
                        )}
                    </g>
                ))}

                {/* Layer 5: Semantic Nodes */}
                {nodes.map((nd) => {
                    const inner = computeNodeInternals(nd);
                    const iconColor = (style.id === 'hand-drawn' && scene.palette?.id !== BRAND_KIT_PALETTE_ID) ? style.ink : nd.accent;
                    const isSelected = interactive && nd.itemIndex >= 0 && selectedItemIdx === nd.itemIndex;

                    return (
                        <g
                            key={nd.id}
                            className={interactive ? 'cursor-pointer' : undefined}
                            onClick={(e) => {
                                if (!interactive) return;
                                e.stopPropagation();
                                if (nd.isCenter) {
                                    setSelectedItemIdx(null);
                                    setEditingTitle(true);
                                } else if (nd.itemIndex >= 0) {
                                    setEditingTitle(false);
                                    setSelectedItemIdx(nd.itemIndex);
                                    setIconPickerOpen(false);
                                }
                            }}
                        >
                            <path
                                d={nd.fillPath}
                                fill={nd.fill}
                                filter={style.shadow ? `url(#${uid}_sh)` : undefined}
                            />
                            {nd.hatchPath && (
                                <path
                                    d={nd.hatchPath}
                                    fill="none"
                                    stroke={nd.accent}
                                    strokeWidth="6"
                                    strokeLinecap="round"
                                    opacity="0.16"
                                />
                            )}
                            {nd.strokePaths.map((p, pi) => (
                                <path
                                    key={pi}
                                    d={p}
                                    fill="none"
                                    stroke={nd.stroke}
                                    strokeWidth={pi === 0 ? style.strokeWidth : Math.max(1, style.strokeWidth * 0.72)}
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    opacity={pi === 0 ? 1 : 0.7}
                                />
                            ))}

                            {/* Selection halo when active */}
                            {isSelected && (
                                <rect
                                    x={nd.x - 5}
                                    y={nd.y - 5}
                                    width={nd.w + 10}
                                    height={nd.h + 10}
                                    rx={(nd.rx || 14) + 4}
                                    fill="none"
                                    stroke="#2563eb"
                                    strokeWidth="2.5"
                                    strokeDasharray="6 4"
                                />
                            )}

                            {/* Icon */}
                            {inner.iconPos && nd.icon && (
                                <SvgIcon
                                    iconKey={nd.icon}
                                    x={inner.iconPos.x}
                                    y={inner.iconPos.y}
                                    size={nd.iconSize || 28}
                                    color={iconColor}
                                />
                            )}

                            {/* Optional step/metric badge */}
                            {nd.metric && (
                                <g>
                                    <rect
                                        x={nd.x + nd.w - 58}
                                        y={nd.y + 10}
                                        width="48"
                                        height="22"
                                        rx="11"
                                        fill={`${nd.accent}20`}
                                    />
                                    <text
                                        x={nd.x + nd.w - 34}
                                        y={nd.y + 25}
                                        textAnchor="middle"
                                        fill={nd.accent}
                                        fontFamily={style.bodyFont}
                                        fontSize="11"
                                        fontWeight="700"
                                    >
                                        {nd.metric.slice(0, 6)}
                                    </text>
                                </g>
                            )}

                            {/* Labels */}
                            {nd.labelLines.map((ln, li) => (
                                <text
                                    key={li}
                                    x={inner.textX}
                                    y={inner.labelStartY + li * inner.labelLH}
                                    textAnchor={inner.textAnchor}
                                    fill={style.text}
                                    fontFamily={style.titleFont}
                                    fontSize={nd.labelSize}
                                    fontWeight="700"
                                >
                                    {ln}
                                </text>
                            ))}

                            {/* Descriptions */}
                            {nd.descLines.map((ln, di) => (
                                <text
                                    key={di}
                                    x={inner.textX}
                                    y={inner.descStartY + di * inner.descLH}
                                    textAnchor={inner.textAnchor}
                                    fill={style.muted}
                                    fontFamily={style.bodyFont}
                                    fontSize={nd.descSize}
                                    fontWeight="400"
                                >
                                    {ln}
                                </text>
                            ))}
                        </g>
                    );
                })}
            </svg>

            {/* INLINE TITLE / CENTER NODE EDITOR POPOVER */}
            {interactive && editingTitle && onChange && (
                <div
                    onClick={(e) => e.stopPropagation()}
                    className="mt-2.5 flex flex-wrap items-center gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-2.5 text-xs"
                    data-testid="visual-title-editor"
                >
                    <input
                        type="text"
                        autoFocus
                        value={normSpec.title}
                        onChange={(e) => patchSpec({ title: e.target.value })}
                        placeholder={__('Visual title')}
                        className="h-8 min-w-[200px] flex-1 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-semibold text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                    />
                    <input
                        type="text"
                        value={normSpec.subtitle}
                        onChange={(e) => patchSpec({ subtitle: e.target.value })}
                        placeholder={__('Subtitle (optional)')}
                        className="h-8 min-w-[180px] flex-1 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                    />
                    {normSpec.archetype === 'hub-spoke' && (
                        <input
                            type="text"
                            value={normSpec.centerLabel}
                            onChange={(e) => patchSpec({ centerLabel: e.target.value })}
                            placeholder={__('Center node label')}
                            className="h-8 w-44 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                        />
                    )}
                    <button
                        type="button"
                        onClick={() => setEditingTitle(false)}
                        aria-label={__('Close')}
                        className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <X className="size-3.5" />
                    </button>
                </div>
            )}

            {/* INLINE SELECTED NODE EDITOR BAR (Napkin contextual pill) */}
            {interactive && selectedItem && onChange && (
                <div
                    onClick={(e) => e.stopPropagation()}
                    className="mt-2.5 grid gap-2 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-2.5 text-xs"
                    data-testid="visual-node-editor"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Icon swap trigger */}
                        <button
                            type="button"
                            onClick={() => setIconPickerOpen((v) => !v)}
                            className={cn(
                                'inline-flex hit h-8 items-center gap-1.5 rounded-lg border border-[var(--ds-border)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]',
                                iconPickerOpen && 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]',
                            )}
                            title={__('Change icon')}
                        >
                            <svg viewBox="0 0 24 24" className="size-4">
                                {(VISUAL_ICONS[selectedItem.icon] || VISUAL_ICONS.sparkles).paths.map((p, i) => (
                                    <path key={i} d={p} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
                                ))}
                            </svg>
                            <span>{__('Icon')}</span>
                        </button>

                        {/* Label */}
                        <input
                            type="text"
                            value={selectedItem.label}
                            onChange={(e) => patchItem(selectedItemIdx, { label: e.target.value })}
                            placeholder={__('Label')}
                            className="h-8 min-w-[160px] flex-1 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-semibold text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                        />

                        {/* Description */}
                        <input
                            type="text"
                            value={selectedItem.description}
                            onChange={(e) => patchItem(selectedItemIdx, { description: e.target.value })}
                            placeholder={__('Short description…')}
                            className="h-8 min-w-[200px] flex-[1.6] rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                        />

                        {/* Node color swatches */}
                        <div className="flex items-center gap-1 pl-1">
                            <Palette className="size-3.5 text-[var(--ds-text-muted)]" />
                            {ELEMENT_COLOR_SWATCHES.slice(0, 7).map((c, idx) => (
                                <button
                                    key={idx}
                                    type="button"
                                    onClick={() => patchItem(selectedItemIdx, { color: c })}
                                    className={cn(
                                        'hit size-4 rounded-full border border-[var(--ds-border)] transition-transform hover:scale-110',
                                        selectedItem.color === c && 'ring-2 ring-[var(--ds-brand)] ring-offset-1',
                                    )}
                                    style={{ backgroundColor: c || 'transparent' }}
                                    title={c || __('Theme default')}
                                />
                            ))}
                        </div>

                        {/* Add / Remove node */}
                        <button
                            type="button"
                            disabled={normSpec.items.length >= 8}
                            onClick={addItem}
                            aria-label={__('Add item')}
                            className="inline-flex hit h-8 items-center gap-1 rounded-lg border border-[var(--ds-border)] px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-40"
                        >
                            <Plus className="size-3.5" />
                        </button>
                        <button
                            type="button"
                            disabled={normSpec.items.length <= 2}
                            onClick={() => removeItem(selectedItemIdx)}
                            aria-label={__('Delete')}
                            className="inline-flex hit h-8 items-center gap-1 rounded-lg border border-[var(--ds-border)] px-2 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-danger)]/10 hover:text-[var(--ds-danger)] disabled:opacity-40"
                        >
                            <Trash2 className="size-3.5" />
                        </button>
                        <button
                            type="button"
                            onClick={() => { setSelectedItemIdx(null); setIconPickerOpen(false); }}
                            aria-label={__('Close')}
                            className="grid hit size-7 place-items-center rounded-lg text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            <X className="size-3.5" />
                        </button>
                    </div>

                    {/* Icon search & grid popover */}
                    {iconPickerOpen && (
                        <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-2" data-testid="visual-icon-picker">
                            <div className="relative">
                                <Search className="pointer-events-none absolute left-2.5 top-2 size-3.5 text-[var(--ds-text-muted)]" />
                                <input
                                    type="text"
                                    autoFocus
                                    value={iconQuery}
                                    onChange={(e) => setIconQuery(e.target.value)}
                                    placeholder={__('Search an icon (e.g. team, finance, rocket, security)…')}
                                    className="h-7.5 w-full rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] pl-8 pr-2.5 text-xs text-[var(--ds-text-primary)] outline-none focus:border-[var(--ds-brand)]"
                                />
                            </div>
                            <div className="grid grid-cols-6 gap-1.5 sm:grid-cols-8">
                                {filteredIcons.map((ic) => (
                                    <button
                                        key={ic.key}
                                        type="button"
                                        onClick={() => {
                                            patchItem(selectedItemIdx, { icon: ic.key });
                                            setIconPickerOpen(false);
                                            setIconQuery('');
                                        }}
                                        title={ic.label}
                                        className={cn(
                                            'flex flex-col items-center gap-0.5 rounded-lg border p-1.5 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]',
                                            selectedItem.icon === ic.key
                                                ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                                : 'border-[var(--ds-border-divider)] text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <svg viewBox="0 0 24 24" className="size-4">
                                            {ic.paths.map((p, pi) => (
                                                <path key={pi} d={p} fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" />
                                            ))}
                                        </svg>
                                        <span className="max-w-full truncate text-[12px]">{ic.label.split('/')[0].trim()}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
