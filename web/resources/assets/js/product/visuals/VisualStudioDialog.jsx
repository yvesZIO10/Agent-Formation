import { useCallback, useEffect, useMemo, useState } from 'react';
import { IconCheck as Check, IconDownload as Download, IconPhotoDown as ImageDown, IconStack2 as Layers, IconLoader2 as Loader2, IconPalette as Palette, IconPlus as Plus, IconSearch as Search, IconSparkles as Sparkles, IconWand as Wand2, IconBolt as Zap } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../ui/dropdown-menu';
import {
    VisualRenderer,
    exportVisualAsPng,
    exportVisualAsSvg,
} from './VisualRenderer.jsx';
import {
    VISUAL_ARCHETYPES,
    VISUAL_ARCHETYPE_KEYS,
    buildVisualFromText,
    makeVisualItemId,
    normalizeVisualSpec,
} from './visual-spec.js';
import {
    DEFAULT_VISUAL_PALETTE,
    DEFAULT_VISUAL_STYLE,
    VISUAL_PALETTES,
    VISUAL_STYLES,
} from './visual-styles.js';

/**
 * Napkin AI–inspired Visual Studio Dialog:
 * - Left sidebar: AI Suggestions (6 live vector thumbnails for the same content) + Search & all 10 archetypes
 * - Right stage: Style presets (Croquis main levée default, Marqueur, Deck épuré, Éditorial, Blueprint, Nuit),
 *   Palettes, Aspect ratio, Export SVG/PNG, and live interactive SVG canvas (inline edit text, swap icons, add/delete items).
 */
export function VisualStudioDialog({
    open,
    onOpenChange,
    workspaceId = null,
    initialText = '',
    initialSpec = null,
    autoGenerate = false,
    submitLabel = null,
    onConfirm,
}) {
    const [promptText, setPromptText] = useState('');
    const [instruction, setInstruction] = useState('');
    const [spec, setSpec] = useState(() => normalizeVisualSpec(initialSpec || buildVisualFromText(initialText)));
    const [generating, setGenerating] = useState(false);
    const [searchArch, setSearchArch] = useState('');
    const [showAllArchetypes, setShowAllArchetypes] = useState(false);

    const runGenerate = useCallback(async (textToUse, instrToUse = '', currentStyle = DEFAULT_VISUAL_STYLE, currentPalette = DEFAULT_VISUAL_PALETTE) => {
        const cleanText = String(textToUse || '').trim();
        const cleanInstr = String(instrToUse || '').trim();
        if (!cleanText && !cleanInstr) return;

        // Show instant heuristic draft right away so the canvas feels zero-latency while AI refines!
        setSpec((prev) => buildVisualFromText(cleanText || cleanInstr, {
            style: prev?.style || currentStyle,
            palette: prev?.palette || currentPalette,
        }));

        if (!workspaceId) return;
        setGenerating(true);
        try {
            const res = await api('POST', `/api/workspaces/${workspaceId}/visuals/generate`, {
                text: cleanText,
                instruction: cleanInstr,
                style: currentStyle,
                palette: currentPalette,
            });
            if (res?.data) {
                setSpec((prev) => normalizeVisualSpec({
                    ...res.data,
                    style: prev?.style || res.data.style || DEFAULT_VISUAL_STYLE,
                    palette: prev?.palette || res.data.palette || DEFAULT_VISUAL_PALETTE,
                }));
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setGenerating(false);
        }
    }, [workspaceId]);

    useEffect(() => {
        if (!open) return;
        setSearchArch('');
        setShowAllArchetypes(false);
        setInstruction('');

        if (initialSpec) {
            const norm = normalizeVisualSpec(initialSpec);
            setSpec(norm);
            setPromptText(norm.sourceText || initialText || '');
            return;
        }

        const seedText = String(initialText || '').trim();
        setPromptText(seedText);
        if (seedText && autoGenerate) {
            runGenerate(seedText, '', DEFAULT_VISUAL_STYLE, DEFAULT_VISUAL_PALETTE);
        } else {
            setSpec(buildVisualFromText(seedText || 'Processus en 3 étapes\n- Capturer : collecter le besoin\n- Structurer : organiser les idées clés\n- Partager : diffuser un visuel clair'));
        }
    }, [open, initialSpec, initialText, autoGenerate, runGenerate]);

    const visibleArchetypes = useMemo(() => {
        const q = searchArch.trim().toLowerCase();
        if (q) {
            return VISUAL_ARCHETYPE_KEYS.filter((k) => {
                const a = VISUAL_ARCHETYPES[k];
                return `${a.name} ${a.category} ${a.description} ${k}`.toLowerCase().includes(q);
            });
        }
        if (showAllArchetypes) {
            return VISUAL_ARCHETYPE_KEYS;
        }
        const ranked = (spec.suggestions || []).filter((k) => Boolean(VISUAL_ARCHETYPES[k]));
        const out = [...ranked];
        for (const k of VISUAL_ARCHETYPE_KEYS) {
            if (out.length >= 6) break;
            if (!out.includes(k)) out.push(k);
        }
        return out.slice(0, 6);
    }, [searchArch, showAllArchetypes, spec.suggestions]);

    const addItem = () => {
        if (spec.items.length >= 8) return;
        const n = spec.items.length + 1;
        setSpec((prev) => ({
            ...prev,
            items: [
                ...prev.items,
                {
                    id: makeVisualItemId(),
                    label: `${__('Step')} ${n}`,
                    description: __('Add a short detail…'),
                    icon: 'sparkles',
                    metric: String(n),
                    color: null,
                },
            ],
        }));
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Visual generator')}
                className="flex h-[min(90vh,820px)] w-[min(96vw,1180px)] max-w-none flex-col gap-0 overflow-hidden p-0 [&>div:first-child]:border-b [&>div:first-child]:border-[var(--ds-border-divider)] [&>div:first-child]:px-5 [&>div:first-child]:py-3.5"
                data-testid="visual-studio-dialog"
            >
                <div className="flex min-h-0 flex-1 overflow-hidden">
                    {/* LEFT SIDEBAR — Napkin "AI Suggestions" (6 live SVG previews + search + categories) */}
                    <aside className="chat-scroll flex w-72 shrink-0 flex-col gap-3 overflow-y-auto border-r border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/40 p-3.5 sm:w-80">
                        <div className="flex items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--ds-brand)]">
                                <Zap className="size-3.5 fill-current" />
                                <span>{__('AI Suggestions')}</span>
                            </span>
                            {generating && (
                                <span className="inline-flex items-center gap-1 text-[12px] text-[var(--ds-text-muted)]">
                                    <Loader2 className="size-3 animate-spin text-[var(--ds-brand)]" />
                                    <span>{__('Generating…')}</span>
                                </span>
                            )}
                        </div>

                        {/* Source text / prompt box */}
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                runGenerate(promptText, instruction, spec.style, spec.palette);
                            }}
                            className="grid gap-1.5"
                        >
                            <textarea
                                rows={3}
                                value={promptText}
                                onChange={(e) => setPromptText(e.target.value)}
                                placeholder={__('Paste text or describe the diagram you want…')}
                                data-testid="visual-studio-prompt"
                                className="w-full resize-none rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-2 text-xs leading-relaxed text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                            />
                            <div className="flex items-center gap-1.5">
                                <input
                                    type="text"
                                    value={instruction}
                                    onChange={(e) => setInstruction(e.target.value)}
                                    placeholder={__('Refinement (e.g. 4 steps, simpler)…')}
                                    className="h-8 min-w-0 flex-1 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                                />
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={generating || (!promptText.trim() && !instruction.trim())}
                                    data-testid="visual-studio-regenerate"
                                    className="shrink-0 text-xs"
                                >
                                    {generating ? <Loader2 className="size-3.5 animate-spin" /> : <Sparkles className="size-3.5" />}
                                    <span>{__('Generate')}</span>
                                </Button>
                            </div>
                        </form>

                        {/* Search archetypes */}
                        <div className="relative">
                            <Search className="pointer-events-none absolute left-2.5 top-2 size-3.5 text-[var(--ds-text-muted)]" />
                            <input
                                type="text"
                                value={searchArch}
                                onChange={(e) => setSearchArch(e.target.value)}
                                placeholder={__('Search layout (Cycle, Timeline, Matrix…)')}
                                className="h-8 w-full rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] pl-8 pr-2.5 text-xs text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)]"
                            />
                        </div>

                        {/* Live rendered archetype thumbnails (2 columns, exact Napkin AI Suggestions grid) */}
                        <div className="grid grid-cols-2 gap-2" data-testid="visual-archetype-grid">
                            {visibleArchetypes.map((archKey) => {
                                const def = VISUAL_ARCHETYPES[archKey];
                                const active = spec.archetype === archKey;
                                const previewSpec = { ...spec, archetype: archKey };
                                return (
                                    <button
                                        key={archKey}
                                        type="button"
                                        onClick={() => setSpec((prev) => ({ ...prev, archetype: archKey }))}
                                        data-testid={`visual-arch-${archKey}`}
                                        className={cn(
                                            'group flex flex-col gap-1 rounded-xl border bg-[var(--ds-surface-1)] p-1 text-left transition-all',
                                            active
                                                ? 'border-[var(--ds-brand)] ring-2 ring-[var(--ds-brand)]/30'
                                                : 'border-[var(--ds-border-divider)] hover:border-[var(--ds-border)] hover:shadow-2xs',
                                        )}
                                    >
                                        <div className="pointer-events-none aspect-video w-full overflow-hidden rounded-lg">
                                            <VisualRenderer spec={previewSpec} />
                                        </div>
                                        <span className={cn(
                                            'truncate px-1 text-[12px]',
                                            active ? 'font-semibold text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)]',
                                        )}>
                                            {def.name}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>

                        {!searchArch.trim() && (
                            <button
                                type="button"
                                onClick={() => setShowAllArchetypes((v) => !v)}
                                className="mx-auto text-xs font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-brand)]"
                            >
                                {showAllArchetypes ? __('Show top 6') : __('See all 10 layouts…')}
                            </button>
                        )}
                    </aside>

                    {/* RIGHT MAIN STAGE — Style bar + Interactive Live SVG Canvas + Footer */}
                    <div className="flex min-w-0 flex-1 flex-col overflow-hidden bg-[var(--ds-surface-2)]/25">
                        {/* Style / Palette / Ratio / Export bar */}
                        <div className="no-scrollbar flex shrink-0 items-center justify-between gap-2 overflow-x-auto border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2.5">
                            <div className="flex shrink-0 items-center gap-1.5">
                                {/* Styles dropdown (Hand-drawn default!) */}
                                <DropdownMenu modal={false}>
                                    <DropdownMenuTrigger
                                        data-testid="visual-style-trigger"
                                        className="inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                    >
                                        <Wand2 className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                        <span>{VISUAL_STYLES[spec.style]?.name || __('Style')}</span>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="w-60 p-1.5">
                                        {Object.values(VISUAL_STYLES).map((st) => (
                                            <DropdownMenuItem
                                                key={st.id}
                                                onSelect={() => setSpec((prev) => ({ ...prev, style: st.id }))}
                                                data-testid={`visual-style-${st.id}`}
                                                className="h-auto py-1.5"
                                            >
                                                <span
                                                    className="size-5 shrink-0 rounded-md border border-[var(--ds-border)]"
                                                    style={{ backgroundColor: st.bg }}
                                                />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-xs font-medium text-[var(--ds-text-primary)]">{st.name}</span>
                                                    <span className="block truncate text-[12px] text-[var(--ds-text-muted)]">{st.description}</span>
                                                </span>
                                                {spec.style === st.id && <Check className="size-3.5 text-[var(--ds-brand)]" />}
                                            </DropdownMenuItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                {/* Color palette dropdown */}
                                <DropdownMenu modal={false}>
                                    <DropdownMenuTrigger
                                        data-testid="visual-palette-trigger"
                                        className="inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]"
                                    >
                                        <Palette className="size-3.5 shrink-0 text-[var(--ds-text-secondary)]" />
                                        <span>{VISUAL_PALETTES[spec.palette]?.name || __('Palette')}</span>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="w-56 p-1.5">
                                        {Object.values(VISUAL_PALETTES).map((pal) => (
                                            <DropdownMenuItem
                                                key={pal.id}
                                                onSelect={() => setSpec((prev) => ({ ...prev, palette: pal.id }))}
                                            >
                                                <span className="flex items-center -space-x-1">
                                                    {pal.colors.slice(0, 4).map((c, idx) => (
                                                        <span key={idx} className="size-3.5 rounded-full border border-[var(--ds-surface-1)]" style={{ backgroundColor: c }} />
                                                    ))}
                                                </span>
                                                <span className="flex-1 text-xs">{pal.name}</span>
                                                {spec.palette === pal.id && <Check className="size-3.5 text-[var(--ds-brand)]" />}
                                            </DropdownMenuItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>

                                {/* Aspect ratio pills */}
                                <div className="inline-flex h-8 items-center rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/60 p-0.5 text-[12px] font-medium">
                                    {['16:9', '4:3', '1:1'].map((ratio) => (
                                        <button
                                            key={ratio}
                                            type="button"
                                            onClick={() => setSpec((prev) => ({ ...prev, aspectRatio: ratio }))}
                                            className={cn(
                                                'hit h-7 rounded-md px-2 transition-colors',
                                                spec.aspectRatio === ratio ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] shadow-2xs' : 'text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]',
                                            )}
                                        >
                                            {ratio}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            {/* Export SVG / PNG dropdown */}
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger className="inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]">
                                    <Download className="size-3.5 shrink-0" />
                                    <span>{__('Export')}</span>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" className="w-56">
                                    <DropdownMenuItem onSelect={() => exportVisualAsSvg(spec, { filename: spec.title })}>
                                        <Layers className="size-4" /><span>{__('Download SVG')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => exportVisualAsSvg(spec, { transparentBg: true, filename: `${spec.title}-transparent` })}>
                                        <Layers className="size-4" /><span>{__('Download SVG (transparent)')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => exportVisualAsPng(spec, { scale: 2, filename: spec.title })}>
                                        <ImageDown className="size-4" /><span>{__('Download PNG (HD 2×)')}</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => exportVisualAsPng(spec, { scale: 2, transparentBg: true, filename: `${spec.title}-transparent` })}>
                                        <ImageDown className="size-4" /><span>{__('Download PNG (transparent)')}</span>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>

                        {/* Interactive SVG canvas stage */}
                        <div className="chat-scroll flex min-h-0 flex-1 flex-col items-center justify-center overflow-y-auto p-5">
                            <div className="w-full max-w-[760px]">
                                <div className="overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]">
                                    <VisualRenderer
                                        spec={spec}
                                        interactive
                                        onChange={setSpec}
                                    />
                                </div>
                                <p className="mt-2.5 text-center text-[12px] text-[var(--ds-text-muted)]">
                                    {__('Click the title or any block directly on the visual to edit text, swap icons, or change colors.')}
                                </p>
                            </div>
                        </div>

                        {/* Bottom action footer */}
                        <div className="flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-3">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={spec.items.length >= 8}
                                onClick={addItem}
                                className="h-8 text-xs"
                            >
                                <Plus className="size-3.5" />
                                <span>{__('Add item')}</span>
                            </Button>

                            <div className="flex items-center gap-2">
                                <Button type="button" size="sm" variant="outline" onClick={() => onOpenChange(false)}>
                                    {__('Cancel')}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    data-testid="visual-studio-confirm"
                                    onClick={() => {
                                        onConfirm?.(normalizeVisualSpec({ ...spec, sourceText: promptText }));
                                        onOpenChange(false);
                                    }}
                                >
                                    <Check className="size-3.5" />
                                    <span>{submitLabel || (initialSpec ? __('Update visual') : __('Insert visual'))}</span>
                                </Button>
                            </div>
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}
