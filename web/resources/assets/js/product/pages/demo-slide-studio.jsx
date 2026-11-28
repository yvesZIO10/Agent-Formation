import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    ArrowDown, ArrowLeft, ArrowRight, ArrowUp, BarChart3, Check, ChevronDown, ChevronRight, Copy, ExternalLink, FileText, FileVideo, Film, Globe, Image as ImageIcon, KeyRound, LayoutGrid, Link2, List, Lock, Maximize2, MessageSquarePlus, Minimize2, MonitorPlay, Palette, Plus, Quote, Radio, Save, Search, ShieldAlert, Sparkles, Trash2, Type,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { ColorPicker } from '../ui/color-picker';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { Tooltip } from '../ui/tooltip';
import {
    SLIDE_LAYOUTS, SLIDE_THEMES, SlideCanvas, createSlideFromTemplate, normalizeSlideForCanvas, uid,
} from './demo-slide-canvas';
import { duration } from './library';

const folded = (text) => String(text ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/** Safe thumbnail tile with fallback icon when a poster URL fails to load. */
function VideoPosterThumb({ posterUrl }) {
    const [broken, setBroken] = useState(false);
    useEffect(() => {
        setBroken(false);
    }, [posterUrl]);

    return (
        <span className="relative aspect-video w-16 shrink-0 overflow-hidden rounded bg-fill-2">
            {posterUrl && !broken
                ? <img src={posterUrl} alt="" loading="lazy" onError={() => setBroken(true)} className="size-full object-cover" />
                : <FileVideo className="absolute inset-0 m-auto size-4 text-label-3" aria-hidden />}
        </span>
    );
}

/** Searchable visual library video picker embedded inside a slide block inspector. */
export function SlideLibraryVideoPicker({ tutorials, selectedId, onSelect }) {
    const [query, setQuery] = useState('');

    if (tutorials.length === 0) {
        return (
            <div className="rounded-lg border border-dashed border-stroke bg-fill-1/40 p-3 text-xs text-muted-foreground" data-testid="demo-video-picker-empty">
                <p className="font-medium text-label-1">{__('No ready video in your library yet.')}</p>
                <p className="mt-1">
                    <Link to="/app/chat" className="font-medium text-primary hover:underline">{__('Create a video with the assistant')}</Link>
                </p>
            </div>
        );
    }

    const words = folded(query).split(/\s+/).filter(Boolean);
    const found = tutorials.filter((one) => {
        const hay = folded(`${one.title} ${one.software?.name ?? ''} ${one.description ?? ''}`);
        return words.every((w) => hay.includes(w));
    });

    return (
        <div className="grid gap-2" data-testid="demo-video-picker">
            <div className="relative">
                <Search className="pointer-events-none absolute left-2.5 top-1/2 size-3.5 -translate-y-1/2 text-label-3" aria-hidden />
                <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={__('Search a library video by title or software')}
                    aria-label={__('Search a library video')}
                    className="h-8 w-full rounded-md border border-separator bg-surface pl-8 pr-2.5 text-xs focus:outline-none focus-visible:border-label-3"
                />
            </div>
            <p className="text-[11px] text-label-2">
                {found.length === tutorials.length
                    ? (tutorials.length === 1 ? __('1 video available') : __(':count videos available', { count: tutorials.length }))
                    : __(':found of :count videos', { found: found.length, count: tutorials.length })}
            </p>
            {found.length === 0 ? (
                <p className="py-3 text-center text-xs text-muted-foreground">{__('No video matches this search.')}</p>
            ) : (
                <ul className="subtle-scroll grid max-h-52 gap-1 overflow-y-auto rounded-lg border border-hairline p-1" role="listbox" aria-label={__('Library videos')}>
                    {found.slice(0, 80).map((one) => {
                        const selected = one.video_id === selectedId;
                        return (
                            <li key={one.video_id}>
                                <button
                                    type="button"
                                    role="option"
                                    aria-selected={selected}
                                    onClick={() => onSelect(one)}
                                    className={cn(
                                        'flex w-full items-center gap-2.5 rounded-md p-1.5 text-left text-xs transition-colors',
                                        selected ? 'bg-primary/12 ring-1 ring-primary/40' : 'hover:bg-fill-1',
                                    )}
                                >
                                    <VideoPosterThumb posterUrl={one.poster_url} />
                                    <span className="min-w-0 flex-1">
                                        <span className="line-clamp-2 font-medium text-label-1">{one.title}</span>
                                        <span className="text-[11px] text-label-3">
                                            {duration(one.duration_ms)}{one.software ? ` · ${one.software.name}` : ''}
                                        </span>
                                    </span>
                                    {selected && <Check className="size-3.5 shrink-0 text-primary" aria-hidden />}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

function defaultBlock(type) {
    switch (type) {
        case 'heading':
            return { id: uid('h'), type: 'heading', slot: 'main', text: __('Section heading'), size: 'md' };
        case 'text':
            return { id: uid('t'), type: 'text', slot: 'main', text: __('Explain the key benefit clearly in 2 short sentences.') };
        case 'bullets':
            return { id: uid('b'), type: 'bullets', slot: 'main', items: [__('First key point'), __('Second key point')] };
        case 'metrics':
            return {
                id: uid('m'),
                type: 'metrics',
                slot: 'main',
                items: [
                    { value: '3×', label: __('Faster') },
                    { value: '-40%', label: __('Time saved') },
                ],
            };
        case 'library_video':
            return { id: uid('v'), type: 'library_video', slot: 'media', media_asset_id: null, title: '', caption: '', autoplay: false };
        case 'image':
            return { id: uid('img'), type: 'image', slot: 'media', url: '', caption: '', fit: 'cover' };
        case 'quote':
            return { id: uid('q'), type: 'quote', slot: 'main', text: __('Customer proof or key takeaway.'), author: '' };
        case 'poll':
            return {
                id: uid('p'),
                type: 'poll',
                slot: 'media',
                question: __('What matters most to your team?'),
                options: [__('Speed & automation'), __('Team visibility'), __('Easy integration')],
            };
        case 'cta':
            return { id: uid('c'), type: 'cta', slot: 'main', label: __('Book a call'), url: '', description: '' };
        default:
            return { id: uid('t'), type: 'text', slot: 'main', text: '' };
    }
}

const BLOCK_META = () => ({
    heading: { label: __('Heading'), icon: Type },
    text: { label: __('Text'), icon: FileText },
    bullets: { label: __('Bullet list'), icon: List },
    metrics: { label: __('KPI metrics'), icon: BarChart3 },
    library_video: { label: __('Library video'), icon: Film },
    image: { label: __('Image'), icon: ImageIcon },
    quote: { label: __('Quote / highlight'), icon: Quote },
    poll: { label: __('Poll component'), icon: MessageSquarePlus },
    cta: { label: __('CTA component'), icon: Sparkles },
});

function ensureEditableRichSlide(slide) {
    const norm = normalizeSlideForCanvas(slide);
    return {
        ...slide,
        kind: 'slide',
        title: slide.title || norm.heading || __('Slide'),
        duration_sec: Number(slide.duration_sec) || 90,
        speaker_notes: slide.speaker_notes || '',
        content: {
            theme: norm.theme,
            layout: norm.layout,
            accent: norm.accent,
            eyebrow: norm.eyebrow,
            heading: norm.heading,
            subheading: norm.subheading,
            bullets: [],
            highlight: '',
            blocks: norm.blocks.map((b) => ({ ...b })),
        },
    };
}

/**
 * Canva-like 16:9 Visual Slide Studio — native to Agent-Formation.
 * Library videos, polls and CTAs are composable elements INSIDE rich styled slides.
 */
export function DemoSlideStudio({
    slides,
    onSaveSlides,
    saving,
    tutorials,
    company,
    demoTitle,
}) {
    const [localSlides, setLocalSlides] = useState(() => slides || []);
    const [lastSyncedKey, setLastSyncedKey] = useState(() => JSON.stringify(slides || []));
    const [selectedIdx, setSelectedIdx] = useState(0);
    const [selectedBlockId, setSelectedBlockId] = useState(null);
    const [inspectorTab, setInspectorTab] = useState('content'); // content | style | notes
    const [fullscreen, setFullscreen] = useState(false);

    useEffect(() => {
        if (!fullscreen) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') setFullscreen(false);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [fullscreen]);

    const incomingKey = JSON.stringify(slides || []);
    if (incomingKey !== lastSyncedKey && !saving) {
        setLocalSlides(slides || []);
        setLastSyncedKey(incomingKey);
        if (selectedIdx >= (slides || []).length) {
            setSelectedIdx(Math.max(0, (slides || []).length - 1));
        }
    }

    const dirty = JSON.stringify(localSlides) !== lastSyncedKey;
    const tutorialsMap = useMemo(() => new Map((tutorials || []).map((t) => [t.video_id, t])), [tutorials]);

    const currentRaw = localSlides[selectedIdx] || null;
    const currentSlide = currentRaw ? ensureEditableRichSlide(currentRaw) : null;
    const blocks = currentSlide?.content?.blocks || [];
    const selectedBlock = blocks.find((b) => b.id === selectedBlockId) || null;
    const blockMeta = BLOCK_META();

    const updateCurrentSlide = (updater) => {
        setLocalSlides((prev) => prev.map((s, idx) => {
            if (idx !== selectedIdx) return s;
            const editable = ensureEditableRichSlide(s);
            return updater(editable);
        }));
    };

    const addSlide = (templateId) => {
        const fresh = createSlideFromTemplate(templateId, demoTitle);
        setLocalSlides((prev) => {
            const next = [...prev, fresh];
            setSelectedIdx(next.length - 1);
            setSelectedBlockId(fresh.content?.blocks?.[0]?.id || null);
            return next;
        });
    };

    const duplicateSlide = (idx) => {
        const src = localSlides[idx];
        if (!src) return;
        const copy = JSON.parse(JSON.stringify(src));
        delete copy.id;
        copy.title = `${copy.title || __('Slide')} (${__('copy')})`;
        if (Array.isArray(copy.content?.blocks)) {
            copy.content.blocks = copy.content.blocks.map((b) => ({ ...b, id: uid(b.type.slice(0, 2)) }));
        }
        setLocalSlides((prev) => {
            const next = [...prev.slice(0, idx + 1), copy, ...prev.slice(idx + 1)];
            setSelectedIdx(idx + 1);
            return next;
        });
    };

    const moveSlide = (idx, delta) => {
        const target = idx + delta;
        if (target < 0 || target >= localSlides.length) return;
        setLocalSlides((prev) => {
            const next = [...prev];
            [next[idx], next[target]] = [next[target], next[idx]];
            return next;
        });
        setSelectedIdx(target);
    };

    const removeSlide = (idx) => {
        setLocalSlides((prev) => {
            const next = prev.filter((_, i) => i !== idx);
            setSelectedIdx(Math.max(0, Math.min(idx, next.length - 1)));
            setSelectedBlockId(null);
            return next;
        });
    };

    const addBlock = (type) => {
        if (!currentSlide) return;
        const blk = defaultBlock(type);
        updateCurrentSlide((s) => {
            const isMedia = type === 'library_video' || type === 'image';
            const nextLayout = isMedia && (s.content.layout === 'hero' || s.content.layout === 'freeform')
                ? 'split_media'
                : s.content.layout;
            return {
                ...s,
                content: {
                    ...s.content,
                    layout: nextLayout,
                    blocks: [...(s.content.blocks || []), blk],
                },
            };
        });
        setSelectedBlockId(blk.id);
        setInspectorTab('content');
    };

    const updateBlock = (blockId, patch) => {
        updateCurrentSlide((s) => ({
            ...s,
            content: {
                ...s.content,
                blocks: (s.content.blocks || []).map((b) => (b.id === blockId ? { ...b, ...patch } : b)),
            },
        }));
    };

    const moveBlock = (blockId, delta) => {
        updateCurrentSlide((s) => {
            const list = [...(s.content.blocks || [])];
            const idx = list.findIndex((b) => b.id === blockId);
            const target = idx + delta;
            if (idx < 0 || target < 0 || target >= list.length) return s;
            [list[idx], list[target]] = [list[target], list[idx]];
            return { ...s, content: { ...s.content, blocks: list } };
        });
    };

    const removeBlock = (blockId) => {
        updateCurrentSlide((s) => ({
            ...s,
            content: {
                ...s.content,
                blocks: (s.content.blocks || []).filter((b) => b.id !== blockId),
            },
        }));
        if (selectedBlockId === blockId) setSelectedBlockId(null);
    };

    const loadStarterDeck = () => {
        const starter = [
            createSlideFromTemplate('hero', demoTitle),
            createSlideFromTemplate('split_video', demoTitle),
            createSlideFromTemplate('closing_cta', demoTitle),
        ];
        setLocalSlides(starter);
        setSelectedIdx(0);
        setSelectedBlockId(null);
    };

    const handleSave = async () => {
        const cleaned = localSlides.map((s, idx) => {
            const rich = ensureEditableRichSlide(s);
            const firstVideo = (rich.content.blocks || []).find((b) => b.type === 'library_video' && b.media_asset_id);
            return {
                kind: 'slide',
                title: (rich.title || rich.content.heading || `${__('Slide')} ${idx + 1}`).trim(),
                duration_sec: Math.max(15, Number(rich.duration_sec) || 90),
                speaker_notes: rich.speaker_notes || '',
                media_asset_id: firstVideo?.media_asset_id || null,
                content: rich.content,
            };
        });
        const ok = await onSaveSlides?.(cleaned);
        if (ok) {
            setLastSyncedKey(JSON.stringify(localSlides));
        }
    };

    const totalMin = Math.max(1, Math.round(localSlides.reduce((sum, s) => sum + (Number(s.duration_sec) || 90), 0) / 60));

    return (
        <Card
            className={cn(
                'overflow-hidden',
                fullscreen && 'fixed inset-0 z-50 flex flex-col rounded-none border-0 shadow-none',
            )}
            data-testid="canva-slide-studio"
        >
            {/* Studio Header Bar */}
            <header className="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-hairline bg-surface px-5 py-3.5">
                <div className="grid gap-0.5">
                    <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                        <LayoutGrid className="size-4 text-primary" />{__('Visual slide studio')}
                    </h2>
                    {!fullscreen && (
                        <p className="text-xs text-muted-foreground">
                            {__('Design rich 16:9 slides with styles, layouts, library videos, KPIs, polls and CTAs embedded directly on stage.')}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {localSlides.length > 0 && (
                        <span className="text-xs tabular-nums text-label-2">
                            {localSlides.length === 1 ? __('1 slide') : __(':n slides', { n: localSlides.length })} · ~{totalMin} min
                        </span>
                    )}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button type="button" variant="outline" size="sm" data-testid="add-rich-slide-btn">
                                <Plus className="size-3.5" />{__('New slide')}
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-60">
                            <DropdownMenuItem onSelect={() => addSlide('hero')}>{__('Hero cover')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => addSlide('split_video')}>{__('Split text + library video')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => addSlide('kpi')}>{__('Key metrics (KPI) & quote')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => addSlide('poll_slide')}>{__('Slide with interactive poll')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => addSlide('closing_cta')}>{__('Closing slide with CTA')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={() => addSlide('blank')}>{__('Blank styled slide')}</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    {localSlides.length > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setFullscreen((v) => !v)}
                            data-testid="toggle-slide-studio-fullscreen"
                        >
                            {fullscreen ? <Minimize2 className="size-3.5" /> : <Maximize2 className="size-3.5" />}
                            {fullscreen ? __('Exit full screen') : __('Full screen')}
                        </Button>
                    )}
                    {dirty && (
                        <Button type="button" size="sm" busy={saving} onClick={handleSave} data-testid="save-slides-studio-btn">
                            <Save className="size-3.5" />{__('Save slides')}
                        </Button>
                    )}
                </div>
            </header>

            {localSlides.length === 0 ? (
                <div className="grid justify-items-center gap-3 px-6 py-10 text-center" data-testid="slide-studio-empty">
                    <span className="grid size-11 place-items-center rounded-2xl bg-primary/10 text-primary">
                        <Palette className="size-5" />
                    </span>
                    <p className="text-sm font-semibold text-label-1">{__('Start designing your presentation deck')}</p>
                    <p className="max-w-md text-xs leading-relaxed text-muted-foreground">
                        {__('Create styled 16:9 slides and drop in library videos, visuals, metrics, polls or a call to action — your AI agent will present them live.')}
                    </p>
                    <div className="flex flex-wrap justify-center gap-2 pt-1">
                        <Button type="button" size="sm" onClick={() => addSlide('hero')} data-testid="studio-empty-add-hero">
                            <Plus className="size-3.5" />{__('Create first slide')}
                        </Button>
                        <Button type="button" variant="outline" size="sm" onClick={loadStarterDeck} data-testid="studio-load-starter-deck">
                            <Sparkles className="size-3.5" />{__('Start from a 3-slide styled deck')}
                        </Button>
                    </div>
                </div>
            ) : (
                <div className={cn(
                    'grid min-h-0 flex-1 grid-cols-1',
                    fullscreen
                        ? 'lg:grid-cols-[204px_minmax(0,1fr)_356px]'
                        : 'lg:grid-cols-[minmax(0,1fr)_344px]',
                )}>
                    {/* SLIDE FILMSTRIP: vertical left rail in fullscreen, spacious top filmstrip inline so the 16:9 canvas gets max width */}
                    <aside
                        className={cn(
                            'subtle-scroll flex gap-2.5 bg-fill-1/35 p-3',
                            fullscreen
                                ? 'overflow-x-auto border-b border-hairline lg:flex-col lg:overflow-x-hidden lg:overflow-y-auto lg:border-r lg:border-b-0'
                                : 'overflow-x-auto border-b border-hairline lg:col-span-2',
                        )}
                    >
                        {localSlides.map((s, idx) => {
                            const active = idx === selectedIdx;
                            return (
                                <div
                                    key={s.id || `thumb-${idx}`}
                                    className={cn(
                                        'group relative shrink-0 rounded-xl border p-1.5 transition-all',
                                        fullscreen ? 'w-44 lg:w-full' : 'w-44',
                                        active ? 'border-primary bg-primary/8 shadow-xs' : 'border-hairline bg-surface hover:border-stroke',
                                    )}
                                >
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setSelectedIdx(idx);
                                            setSelectedBlockId(null);
                                        }}
                                        className="block w-full text-left"
                                        data-testid={`slide-thumb-${idx + 1}`}
                                    >
                                        <div className="mb-1 flex items-center justify-between gap-1 text-[11px]">
                                            <span className={cn('font-semibold tabular-nums', active ? 'text-primary' : 'text-label-3')}>{idx + 1}</span>
                                            <span className="truncate font-medium text-label-2">{s.title || __('Slide')}</span>
                                        </div>
                                        <SlideCanvas slide={s} company={company} tutorialsMap={tutorialsMap} mode="thumb" />
                                    </button>
                                    <div className="mt-1.5 flex items-center justify-end gap-0.5 opacity-80 transition-opacity group-hover:opacity-100">
                                        <button
                                            type="button"
                                            disabled={idx === 0}
                                            onClick={() => moveSlide(idx, -1)}
                                            aria-label={__('Move up')}
                                            className="rounded p-1 text-label-3 hover:bg-fill-2 hover:text-label-1 disabled:opacity-30"
                                        >
                                            {fullscreen ? <ArrowUp className="size-3" /> : <ArrowLeft className="size-3" />}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={idx === localSlides.length - 1}
                                            onClick={() => moveSlide(idx, 1)}
                                            aria-label={__('Move down')}
                                            className="rounded p-1 text-label-3 hover:bg-fill-2 hover:text-label-1 disabled:opacity-30"
                                        >
                                            {fullscreen ? <ArrowDown className="size-3" /> : <ArrowRight className="size-3" />}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => duplicateSlide(idx)}
                                            aria-label={__('Duplicate')}
                                            className="rounded p-1 text-label-3 hover:bg-fill-2 hover:text-label-1"
                                        >
                                            <Copy className="size-3" />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => removeSlide(idx)}
                                            aria-label={__('Delete')}
                                            className="rounded p-1 text-label-3 hover:bg-destructive/10 hover:text-destructive"
                                        >
                                            <Trash2 className="size-3" />
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                    </aside>

                    {/* CENTER: Spacious Proportional 16:9 Canva-like Canvas + Clean Compact Toolbars */}
                    <div className="flex min-w-0 flex-col justify-between gap-4 bg-ground/75 p-4 sm:p-6">
                        {/* Single-row Theme Swatches + Layout Switcher */}
                        {currentSlide && (
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="flex items-center gap-1.5">
                                    <span className="mr-1 text-xs font-medium text-label-3">{__('Theme')}</span>
                                    {SLIDE_THEMES.map((th) => {
                                        const isCur = currentSlide.content.theme === th.id;
                                        return (
                                            <Tooltip key={th.id} label={th.label()} side="top">
                                                <button
                                                    type="button"
                                                    onClick={() => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, theme: th.id } }))}
                                                    aria-label={th.label()}
                                                    aria-pressed={isCur}
                                                    className={cn(
                                                        'grid size-7 place-items-center rounded-full border transition-all',
                                                        isCur ? 'border-primary ring-2 ring-primary/35' : 'border-stroke hover:scale-105',
                                                    )}
                                                >
                                                    <span className="size-5 rounded-full border border-black/15" style={{ background: th.swatch }} />
                                                </button>
                                            </Tooltip>
                                        );
                                    })}
                                </div>
                                <div className="w-48">
                                    <Select
                                        value={currentSlide.content.layout}
                                        onValueChange={(layout) => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, layout } }))}
                                        options={SLIDE_LAYOUTS.map((l) => ({ value: l.id, label: l.label() }))}
                                    />
                                </div>
                            </div>
                        )}

                        {/* Live Proportional 960×540 WYSIWYG Slide Preview (ZERO clipping!) */}
                        {currentSlide && (
                            <div className={cn('mx-auto w-full', fullscreen ? 'max-w-5xl' : 'max-w-4xl')}>
                                <SlideCanvas
                                    slide={currentSlide}
                                    company={company}
                                    tutorialsMap={tutorialsMap}
                                    mode="studio"
                                    selectedBlockId={selectedBlockId}
                                    onSelectBlock={(bid) => {
                                        setSelectedBlockId(bid);
                                        if (bid) setInspectorTab('content');
                                    }}
                                />
                            </div>
                        )}

                        {/* Composable Element Palette (Add elements INTO the current slide) */}
                        {currentSlide && (
                            <div className="rounded-xl border border-hairline bg-surface px-3.5 py-2.5">
                                <div className="flex flex-wrap items-center gap-1.5" data-testid="slide-element-palette">
                                    <span className="mr-1 text-xs font-medium text-label-3">
                                        {__('Add:')}
                                    </span>
                                    {[
                                        ['bullets', List, __('Bullets')],
                                        ['text', FileText, __('Text')],
                                        ['library_video', Film, tutorials.length > 0 ? `${__('Library video')} (${tutorials.length})` : __('Library video')],
                                        ['image', ImageIcon, __('Image')],
                                        ['metrics', BarChart3, __('KPI metrics')],
                                        ['quote', Quote, __('Quote')],
                                        ['poll', MessageSquarePlus, __('Poll')],
                                        ['cta', Sparkles, __('CTA')],
                                    ].map(([type, Icon, label]) => (
                                        <Button
                                            key={type}
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="h-8 text-xs"
                                            onClick={() => addBlock(type)}
                                            data-testid={`add-block-${type}`}
                                        >
                                            <Icon className="size-3.5" />{label}
                                        </Button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* RIGHT INSPECTOR: Slide content, Selected block editor, Style, AI Notes */}
                    {currentSlide && (
                        <aside className={cn(
                            'subtle-scroll flex flex-col border-t border-hairline bg-surface lg:overflow-y-auto lg:border-t-0 lg:border-l',
                            fullscreen ? 'min-h-0' : 'lg:max-h-[680px]',
                        )}>
                            <div className="flex shrink-0 items-center gap-1 border-b border-hairline p-2" role="tablist">
                                {[
                                    ['content', __('Content')],
                                    ['style', __('Style')],
                                    ['notes', __('AI notes')],
                                ].map(([k, lbl]) => (
                                    <button
                                        key={k}
                                        type="button"
                                        role="tab"
                                        aria-selected={inspectorTab === k}
                                        onClick={() => setInspectorTab(k)}
                                        className={cn(
                                            'flex-1 rounded-md py-1.5 text-xs font-medium transition-colors',
                                            inspectorTab === k ? 'bg-fill-2 text-label-1' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                                        )}
                                    >
                                        {lbl}
                                    </button>
                                ))}
                            </div>

                            <div className="grid gap-4 p-4">
                                {inspectorTab === 'content' && (
                                    <>
                                        <div className="grid gap-3">
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="sl-eyebrow">{__('Eyebrow tag')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                                                <Input
                                                    id="sl-eyebrow"
                                                    value={currentSlide.content.eyebrow || ''}
                                                    onChange={(e) => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, eyebrow: e.target.value } }))}
                                                    placeholder={__('e.g. KEY FEATURE')}
                                                    maxLength={60}
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="sl-heading">{__('Slide headline')}</Label>
                                                <Input
                                                    id="sl-heading"
                                                    value={currentSlide.content.heading || ''}
                                                    onChange={(e) => updateCurrentSlide((s) => ({
                                                        ...s,
                                                        title: e.target.value || s.title,
                                                        content: { ...s.content, heading: e.target.value },
                                                    }))}
                                                    placeholder={__('Main on-screen headline')}
                                                    maxLength={200}
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="sl-sub">{__('Subtitle')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                                                <Input
                                                    id="sl-sub"
                                                    value={currentSlide.content.subheading || ''}
                                                    onChange={(e) => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, subheading: e.target.value } }))}
                                                    placeholder={__('One short supporting line')}
                                                    maxLength={300}
                                                />
                                            </div>
                                        </div>

                                        {/* Elements on this slide */}
                                        <div className="grid gap-2 border-t border-hairline pt-3">
                                            <div className="flex items-center justify-between">
                                                <p className="text-xs font-semibold text-label-1">{__('Elements on this slide')} ({blocks.length})</p>
                                            </div>
                                            {blocks.length === 0 ? (
                                                <p className="rounded-lg border border-dashed border-stroke p-3 text-xs text-muted-foreground">
                                                    {__('Click any element button below the canvas to insert bullets, a library video, KPIs, a poll or a CTA.')}
                                                </p>
                                            ) : (
                                                <div className="grid gap-2">
                                                    {blocks.map((blk, bIdx) => {
                                                        const meta = blockMeta[blk.type] || { label: blk.type, icon: FileText };
                                                        const Icon = meta.icon;
                                                        const isSel = selectedBlock?.id === blk.id;
                                                        return (
                                                            <div
                                                                key={blk.id}
                                                                className={cn(
                                                                    'rounded-xl border transition-colors',
                                                                    isSel ? 'border-primary bg-primary/4' : 'border-hairline bg-surface',
                                                                )}
                                                            >
                                                                <div className="flex items-center gap-1.5 px-2.5 py-2">
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setSelectedBlockId(isSel ? null : blk.id)}
                                                                        className="flex min-w-0 flex-1 items-center gap-2 text-left text-xs font-medium text-label-1"
                                                                    >
                                                                        <Icon className="size-3.5 shrink-0 text-primary" />
                                                                        <span className="truncate">{meta.label}</span>
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        disabled={bIdx === 0}
                                                                        onClick={() => moveBlock(blk.id, -1)}
                                                                        aria-label={__('Move up')}
                                                                        className="rounded p-1 text-label-3 hover:bg-fill-1 disabled:opacity-30"
                                                                    >
                                                                        <ArrowUp className="size-3" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        disabled={bIdx === blocks.length - 1}
                                                                        onClick={() => moveBlock(blk.id, 1)}
                                                                        aria-label={__('Move down')}
                                                                        className="rounded p-1 text-label-3 hover:bg-fill-1 disabled:opacity-30"
                                                                    >
                                                                        <ArrowDown className="size-3" />
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => removeBlock(blk.id)}
                                                                        aria-label={__('Delete')}
                                                                        className="rounded p-1 text-label-3 hover:bg-destructive/10 hover:text-destructive"
                                                                    >
                                                                        <Trash2 className="size-3" />
                                                                    </button>
                                                                </div>

                                                                {isSel && (
                                                                    <div className="grid gap-3 border-t border-hairline px-3 py-3 text-xs">
                                                                        {(currentSlide.content.layout === 'split_media' || currentSlide.content.layout === 'comparison') && (
                                                                            <div className="flex items-center justify-between gap-2">
                                                                                <span className="text-label-2">{__('Column')}</span>
                                                                                <div className="flex gap-1">
                                                                                    {[['main', __('Column left')], ['media', __('Column right')]].map(([slotVal, slotLbl]) => (
                                                                                        <button
                                                                                            key={slotVal}
                                                                                            type="button"
                                                                                            onClick={() => updateBlock(blk.id, { slot: slotVal })}
                                                                                            className={cn(
                                                                                                'rounded-md border px-2 py-0.5 text-[11px] font-medium',
                                                                                                (blk.slot || 'main') === slotVal ? 'border-primary bg-primary/10 text-primary' : 'border-hairline text-label-2',
                                                                                            )}
                                                                                        >
                                                                                            {slotLbl}
                                                                                        </button>
                                                                                    ))}
                                                                                </div>
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'heading' && (
                                                                            <Input
                                                                                value={blk.text || ''}
                                                                                onChange={(e) => updateBlock(blk.id, { text: e.target.value })}
                                                                                placeholder={__('Heading text')}
                                                                            />
                                                                        )}

                                                                        {blk.type === 'text' && (
                                                                            <Textarea
                                                                                rows={3}
                                                                                value={blk.text || ''}
                                                                                onChange={(e) => updateBlock(blk.id, { text: e.target.value })}
                                                                                placeholder={__('Paragraph copy…')}
                                                                            />
                                                                        )}

                                                                        {blk.type === 'bullets' && (
                                                                            <div className="grid gap-1.5">
                                                                                <Label>{__('One bullet per line')}</Label>
                                                                                <Textarea
                                                                                    rows={4}
                                                                                    value={(blk.items || []).join('\n')}
                                                                                    onChange={(e) => updateBlock(blk.id, { items: e.target.value.split('\n') })}
                                                                                />
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'metrics' && (
                                                                            <div className="grid gap-2">
                                                                                {(blk.items || []).map((item, mi) => (
                                                                                    <div key={mi} className="grid grid-cols-[76px_minmax(0,1fr)_24px] items-center gap-1.5">
                                                                                        <Input
                                                                                            value={item.value || ''}
                                                                                            onChange={(e) => {
                                                                                                const next = [...(blk.items || [])];
                                                                                                next[mi] = { ...next[mi], value: e.target.value };
                                                                                                updateBlock(blk.id, { items: next });
                                                                                            }}
                                                                                            placeholder="3×"
                                                                                        />
                                                                                        <Input
                                                                                            value={item.label || ''}
                                                                                            onChange={(e) => {
                                                                                                const next = [...(blk.items || [])];
                                                                                                next[mi] = { ...next[mi], label: e.target.value };
                                                                                                updateBlock(blk.id, { items: next });
                                                                                            }}
                                                                                            placeholder={__('Label')}
                                                                                        />
                                                                                        <button
                                                                                            type="button"
                                                                                            onClick={() => updateBlock(blk.id, { items: (blk.items || []).filter((_, j) => j !== mi) })}
                                                                                            className="text-label-3 hover:text-destructive"
                                                                                            aria-label={__('Delete')}
                                                                                        >
                                                                                            <Trash2 className="size-3.5" />
                                                                                        </button>
                                                                                    </div>
                                                                                ))}
                                                                                {(blk.items || []).length < 4 && (
                                                                                    <Button
                                                                                        type="button"
                                                                                        variant="outline"
                                                                                        size="sm"
                                                                                        onClick={() => updateBlock(blk.id, { items: [...(blk.items || []), { value: '99%', label: __('Satisfaction') }] })}
                                                                                    >
                                                                                        <Plus className="size-3" />{__('Add metric')}
                                                                                    </Button>
                                                                                )}
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'library_video' && (
                                                                            <div className="grid gap-2.5">
                                                                                <SlideLibraryVideoPicker
                                                                                    tutorials={tutorials}
                                                                                    selectedId={blk.media_asset_id}
                                                                                    onSelect={(t) => updateBlock(blk.id, {
                                                                                        media_asset_id: t.video_id,
                                                                                        title: t.title,
                                                                                        poster_url: t.poster_url || null,
                                                                                    })}
                                                                                />
                                                                                <Input
                                                                                    value={blk.caption || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { caption: e.target.value })}
                                                                                    placeholder={__('Optional video caption')}
                                                                                />
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'image' && (
                                                                            <div className="grid gap-2">
                                                                                <Input
                                                                                    value={blk.url || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { url: e.target.value })}
                                                                                    placeholder="https://…/screenshot.png"
                                                                                />
                                                                                <Input
                                                                                    value={blk.caption || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { caption: e.target.value })}
                                                                                    placeholder={__('Optional caption')}
                                                                                />
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'quote' && (
                                                                            <div className="grid gap-2">
                                                                                <Textarea
                                                                                    rows={3}
                                                                                    value={blk.text || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { text: e.target.value })}
                                                                                    placeholder={__('Quote or key highlight')}
                                                                                />
                                                                                <Input
                                                                                    value={blk.author || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { author: e.target.value })}
                                                                                    placeholder={__('Author or source (optional)')}
                                                                                />
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'poll' && (
                                                                            <div className="grid gap-2">
                                                                                <Input
                                                                                    value={blk.question || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { question: e.target.value })}
                                                                                    placeholder={__('Poll question')}
                                                                                />
                                                                                <Textarea
                                                                                    rows={3}
                                                                                    value={(blk.options || []).join('\n')}
                                                                                    onChange={(e) => updateBlock(blk.id, { options: e.target.value.split('\n') })}
                                                                                    placeholder={__('One option per line')}
                                                                                />
                                                                            </div>
                                                                        )}

                                                                        {blk.type === 'cta' && (
                                                                            <div className="grid gap-2">
                                                                                <Input
                                                                                    value={blk.label || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { label: e.target.value })}
                                                                                    placeholder={__('Button label')}
                                                                                />
                                                                                <Input
                                                                                    value={blk.url || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { url: e.target.value })}
                                                                                    placeholder="https://cal.com/..."
                                                                                />
                                                                                <Input
                                                                                    value={blk.description || ''}
                                                                                    onChange={(e) => updateBlock(blk.id, { description: e.target.value })}
                                                                                    placeholder={__('Supporting line (optional)')}
                                                                                />
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            )}
                                        </div>
                                    </>
                                )}

                                {inspectorTab === 'style' && (
                                    <div className="grid gap-4">
                                        <div className="grid gap-2">
                                            <Label>{__('Visual theme')}</Label>
                                            <div className="grid grid-cols-2 gap-2">
                                                {SLIDE_THEMES.map((th) => {
                                                    const cur = currentSlide.content.theme === th.id;
                                                    return (
                                                        <button
                                                            key={th.id}
                                                            type="button"
                                                            onClick={() => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, theme: th.id } }))}
                                                            className={cn(
                                                                'grid gap-1.5 rounded-lg border p-2 text-left text-xs transition-all',
                                                                cur ? 'border-primary bg-primary/8 font-medium' : 'border-hairline hover:border-stroke',
                                                            )}
                                                        >
                                                            <span className="h-8 w-full rounded border border-black/10" style={{ background: th.swatch }} />
                                                            <span className="truncate">{th.label()}</span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>{__('Slide layout')}</Label>
                                            <Select
                                                value={currentSlide.content.layout}
                                                onValueChange={(layout) => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, layout } }))}
                                                options={SLIDE_LAYOUTS.map((l) => ({ value: l.id, label: l.label() }))}
                                            />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>{__('Slide accent color')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                                            <ColorPicker
                                                value={currentSlide.content.accent || ''}
                                                onChange={(accent) => updateCurrentSlide((s) => ({ ...s, content: { ...s.content, accent: accent || null } }))}
                                                placeholder={__('Company accent')}
                                                clearable
                                                aria-label={__('Slide accent color')}
                                            />
                                        </div>
                                    </div>
                                )}

                                {inspectorTab === 'notes' && (
                                    <div className="grid gap-3">
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="sl-notes">{__('AI presenter notes')}</Label>
                                            <Textarea
                                                id="sl-notes"
                                                rows={6}
                                                value={currentSlide.speaker_notes || ''}
                                                onChange={(e) => updateCurrentSlide((s) => ({ ...s, speaker_notes: e.target.value }))}
                                                placeholder={__('What the AI agent should explain aloud while showing this slide…')}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="sl-dur">{__('Target duration (sec)')}</Label>
                                            <NumberInput
                                                id="sl-dur"
                                                min={15}
                                                max={1800}
                                                value={currentSlide.duration_sec || 90}
                                                onChange={(e) => updateCurrentSlide((s) => ({ ...s, duration_sec: Number(e.target.value) || 90 }))}
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                        </aside>
                    )}
                </div>
            )}
        </Card>
    );
}

/**
 * Live Software Demo Configuration Card (for `live_demo` & `hybrid` modes).
 * Configures the real application URL, allowed domains, improvisation guide steps,
 * encrypted sandbox credentials, and forbidden safety actions.
 */
export function LiveDemoConfigCard({ meta, setMeta, webinarId }) {
    const cfg = meta.live_demo_config || {
        target_url: meta.product_url || '',
        allowed_domains: [],
        allow_improvisation: true,
        auto_login: false,
        login_url: '',
        demo_username: '',
        demo_password: '',
        has_demo_password: false,
        clear_demo_password: false,
        guide_steps: [],
        forbidden_actions: [],
    };
    const [domainDraft, setDomainDraft] = useState('');
    const [forbiddenDraft, setForbiddenDraft] = useState('');
    const [showCredentials, setShowCredentials] = useState(Boolean(cfg.auto_login || cfg.demo_username || cfg.has_demo_password));

    const patchCfg = (patch) => {
        setMeta((m) => {
            const nextCfg = { ...(m.live_demo_config || cfg), ...patch };
            return {
                ...m,
                product_url: patch.target_url !== undefined ? patch.target_url : m.product_url,
                live_demo_config: nextCfg,
            };
        });
    };

    const addDomain = () => {
        const clean = domainDraft.trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0].split(':')[0];
        if (!clean) return;
        const cur = cfg.allowed_domains || [];
        if (!cur.includes(clean)) {
            patchCfg({ allowed_domains: [...cur, clean] });
        }
        setDomainDraft('');
    };

    const addGuideStep = () => {
        const cur = cfg.guide_steps || [];
        patchCfg({
            guide_steps: [
                ...cur,
                { id: uid('step'), title: '', goal: '', url_hint: '' },
            ],
        });
    };

    const addForbidden = () => {
        const clean = forbiddenDraft.trim();
        if (!clean) return;
        patchCfg({ forbidden_actions: [...(cfg.forbidden_actions || []), clean] });
        setForbiddenDraft('');
    };

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="live-demo-config-card">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                        <MonitorPlay className="size-4 text-primary" />{__('Live software piloting')}
                    </h2>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        {__('The agent opens your web app in an isolated cloud browser, shares its screen in real time, clicks, types and improvises based on prospect questions.')}
                    </p>
                </div>
                {webinarId && (
                    <Button variant="outline" size="sm" asChild>
                        <Link to={`/app/webinars/${webinarId}/rehearsal`}>
                            <Radio className="size-3.5" />{__('Test live piloting')}
                        </Link>
                    </Button>
                )}
            </div>

            {/* Target URL & Allowed Domains */}
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="ld-target-url">{__('Application URL to pilot live')}</Label>
                    <Input
                        id="ld-target-url"
                        value={cfg.target_url || ''}
                        onChange={(e) => {
                            const val = e.target.value;
                            let nextDomains = cfg.allowed_domains || [];
                            try {
                                const h = new URL(val.startsWith('http') ? val : `https://${val}`).hostname.toLowerCase();
                                if (h && h.includes('.') && !nextDomains.includes(h)) {
                                    nextDomains = [h, ...nextDomains];
                                }
                            } catch { /* ignore partial url */ }
                            patchCfg({ target_url: val, allowed_domains: nextDomains });
                        }}
                        placeholder="https://app.monproduit.com"
                        maxLength={500}
                    />
                    <p className="text-xs text-label-3">{__('The isolated browser starts on this address as soon as the prospect joins.')}</p>
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="ld-domains">{__('Allowed domains (security boundary)')}</Label>
                    <div className="flex gap-2">
                        <Input
                            id="ld-domains"
                            value={domainDraft}
                            onChange={(e) => setDomainDraft(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    addDomain();
                                }
                            }}
                            placeholder="docs.monproduit.com"
                        />
                        <Button type="button" variant="outline" size="sm" onClick={addDomain}>
                            <Plus className="size-3.5" />{__('Add')}
                        </Button>
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                        {(cfg.allowed_domains || []).map((dom) => (
                            <Badge key={dom} variant="outline" className="gap-1.5 font-mono text-[11px]">
                                <Globe className="size-3 text-label-3" />
                                {dom}
                                <button
                                    type="button"
                                    onClick={() => patchCfg({ allowed_domains: (cfg.allowed_domains || []).filter((d) => d !== dom) })}
                                    className="text-label-3 hover:text-destructive"
                                    aria-label={__('Delete')}
                                >
                                    ×
                                </button>
                            </Badge>
                        ))}
                    </div>
                </div>
            </div>

            {/* Improvisation Toggle & Guide Milestones */}
            <div className="grid gap-3 border-t border-hairline pt-4">
                <div className="flex items-start justify-between gap-4 rounded-xl border border-hairline bg-fill-1/40 p-3.5">
                    <div className="grid gap-0.5">
                        <p className="text-sm font-medium text-label-1">{__('Allow real-time improvisation')}</p>
                        <p className="text-xs text-muted-foreground">
                            {__('When enabled, the agent can explore other menus and screens freely to answer unexpected prospect questions directly inside the product.')}
                        </p>
                    </div>
                    <Switch
                        checked={cfg.allow_improvisation !== false}
                        onCheckedChange={(allow_improvisation) => patchCfg({ allow_improvisation })}
                        aria-label={__('Allow real-time improvisation')}
                    />
                </div>

                <div className="flex items-center justify-between gap-2 pt-1">
                    <div>
                        <p className="text-sm font-medium text-label-1">{__('Demo milestones (guide path)')}</p>
                        <p className="text-xs text-muted-foreground">{__('Key screens and workflows the agent aims to showcase during the live tour.')}</p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addGuideStep} data-testid="add-guide-step-btn">
                        <Plus className="size-3.5" />{__('Add milestone')}
                    </Button>
                </div>

                {(cfg.guide_steps || []).length > 0 && (
                    <div className="grid gap-2.5">
                        {(cfg.guide_steps || []).map((st, idx) => (
                            <div key={st.id || idx} className="grid gap-2 rounded-xl border border-hairline bg-surface p-3 sm:grid-cols-[24px_minmax(0,1fr)_180px_32px] sm:items-start">
                                <span className="pt-2 text-xs font-semibold tabular-nums text-label-3">{idx + 1}.</span>
                                <div className="grid gap-2">
                                    <Input
                                        value={st.title || ''}
                                        onChange={(e) => {
                                            const next = [...(cfg.guide_steps || [])];
                                            next[idx] = { ...next[idx], title: e.target.value };
                                            patchCfg({ guide_steps: next });
                                        }}
                                        placeholder={__('e.g. Create a project and filter by team')}
                                    />
                                    <Input
                                        value={st.goal || ''}
                                        onChange={(e) => {
                                            const next = [...(cfg.guide_steps || [])];
                                            next[idx] = { ...next[idx], goal: e.target.value };
                                            patchCfg({ guide_steps: next });
                                        }}
                                        placeholder={__('What to highlight to the prospect on this screen')}
                                    />
                                </div>
                                <Input
                                    value={st.url_hint || ''}
                                    onChange={(e) => {
                                        const next = [...(cfg.guide_steps || [])];
                                        next[idx] = { ...next[idx], url_hint: e.target.value };
                                        patchCfg({ guide_steps: next });
                                    }}
                                    placeholder="/dashboard"
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="text-destructive"
                                    onClick={() => patchCfg({ guide_steps: (cfg.guide_steps || []).filter((_, j) => j !== idx) })}
                                    aria-label={__('Delete')}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {/* Sandbox Credentials (Collapsible, Encrypted Server-Side) */}
            <div className="border-t border-hairline pt-3">
                <button
                    type="button"
                    onClick={() => setShowCredentials((v) => !v)}
                    aria-expanded={showCredentials}
                    className="flex w-full items-center justify-between gap-2 py-1 text-left text-sm font-medium text-label-1 hover:text-primary"
                >
                    <span className="flex items-center gap-2">
                        {showCredentials ? <ChevronDown className="size-4 text-label-3" /> : <ChevronRight className="size-4 text-label-3" />}
                        <KeyRound className="size-4 text-label-3" />
                        {__('Sandbox demo account (auto-login)')}
                        <span className="text-xs font-normal text-label-3">({__('optional')})</span>
                    </span>
                    {cfg.has_demo_password && !showCredentials && <Badge variant="success">{__('Configured')}</Badge>}
                </button>
                {showCredentials && (
                    <div className="mt-3 grid gap-3 rounded-xl border border-hairline bg-fill-1/35 p-4">
                        <div className="flex items-center justify-between gap-3">
                            <p className="text-xs text-muted-foreground">
                                {__('Encrypted server-side with AES-256-GCM. Never shown or spoken to prospects.')}
                            </p>
                            <Switch
                                checked={Boolean(cfg.auto_login)}
                                onCheckedChange={(auto_login) => patchCfg({ auto_login })}
                                aria-label={__('Enable auto-login')}
                            />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-login-url">{__('Login URL')}</Label>
                                <Input
                                    id="ld-login-url"
                                    value={cfg.login_url || ''}
                                    onChange={(e) => patchCfg({ login_url: e.target.value })}
                                    placeholder="https://app.monproduit.com/login"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-user">{__('Demo email / username')}</Label>
                                <Input
                                    id="ld-user"
                                    value={cfg.demo_username || ''}
                                    onChange={(e) => patchCfg({ demo_username: e.target.value })}
                                    placeholder="demo@monproduit.com"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ld-pass">{__('Demo password')}</Label>
                                <Input
                                    id="ld-pass"
                                    type="password"
                                    autoComplete="new-password"
                                    value={cfg.demo_password || ''}
                                    onChange={(e) => patchCfg({ demo_password: e.target.value, clear_demo_password: false })}
                                    placeholder={cfg.has_demo_password ? '•••••••• (enregistré)' : '••••••••'}
                                />
                            </div>
                        </div>
                        {cfg.has_demo_password && (
                            <div className="flex items-center justify-between text-xs text-label-2">
                                <span className="inline-flex items-center gap-1.5"><Lock className="size-3.5 text-primary" />{__('Sandbox password stored encrypted.')}</span>
                                <button
                                    type="button"
                                    onClick={() => patchCfg({ demo_password: '', has_demo_password: false, clear_demo_password: true })}
                                    className="text-destructive hover:underline"
                                >
                                    {__('Remove stored password')}
                                </button>
                            </div>
                        )}
                    </div>
                )}
            </div>

            {/* Safety Guardrails (Forbidden Actions) */}
            <div className="grid gap-2.5 border-t border-hairline pt-4">
                <div className="flex items-center gap-2">
                    <ShieldAlert className="size-4 text-primary" />
                    <p className="text-sm font-medium text-label-1">{__('Safety guardrails (forbidden actions)')}</p>
                </div>
                <div className="flex gap-2">
                    <Input
                        value={forbiddenDraft}
                        onChange={(e) => setForbiddenDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                addForbidden();
                            }
                        }}
                        placeholder={__('e.g. Never open Billing or delete records')}
                    />
                    <Button type="button" variant="outline" size="sm" onClick={addForbidden}>
                        <Plus className="size-3.5" />{__('Add')}
                    </Button>
                </div>
                {(cfg.forbidden_actions || []).length > 0 && (
                    <ul className="grid gap-1.5">
                        {(cfg.forbidden_actions || []).map((rule, idx) => (
                            <li key={idx} className="flex items-center justify-between gap-2 rounded-lg border border-hairline bg-fill-1/40 px-3 py-2 text-xs text-label-2">
                                <span>{rule}</span>
                                <button
                                    type="button"
                                    onClick={() => patchCfg({ forbidden_actions: (cfg.forbidden_actions || []).filter((_, j) => j !== idx) })}
                                    className="text-label-3 hover:text-destructive"
                                    aria-label={__('Delete')}
                                >
                                    <Trash2 className="size-3.5" />
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Card>
    );
}

/**
 * Cleanly separates Live Interactions (quick overlay polls, closing CTA, smart links)
 * from slides — polls & CTAs act as components, never fake slide kinds.
 */
export function LiveInteractionsCard({ meta, setMeta }) {
    const livePolls = meta.live_polls || [];

    const addLivePoll = () => {
        setMeta((m) => ({
            ...m,
            live_polls: [
                ...(m.live_polls || []),
                {
                    id: uid('poll'),
                    question: __('How do you handle this workflow today?'),
                    options: [__('Spreadsheets'), __('Another tool'), __('Manual process')],
                },
            ],
        }));
    };

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="live-interactions-card">
            <div>
                <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                    <Sparkles className="size-4 text-primary" />{__('Interactions, closing CTA & smart links')}
                </h2>
                <p className="mt-0.5 text-xs text-muted-foreground">
                    {__('Polls and CTAs work like real demo components: trigger a quick poll on top of the live app and display your closing CTA at the end.')}
                </p>
            </div>

            {/* Closing CTA */}
            <div className="grid gap-3 rounded-xl border border-hairline bg-fill-1/30 p-4">
                <p className="text-xs font-semibold text-label-1">{__('End-of-demo call to action (CTA)')}</p>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="da-cta-label">{__('Button label')}</Label>
                        <Input
                            id="da-cta-label"
                            value={meta.cta_label || ''}
                            onChange={(e) => setMeta((m) => ({ ...m, cta_label: e.target.value }))}
                            placeholder={__('Book a call with the founder')}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="da-cta-url">{__('Target URL')}</Label>
                        <Input
                            id="da-cta-url"
                            value={meta.cta_url || ''}
                            onChange={(e) => setMeta((m) => ({ ...m, cta_url: e.target.value }))}
                            placeholder="https://cal.com/mon-equipe/demo"
                        />
                    </div>
                </div>
            </div>

            {/* Quick Live Polls (overlay component during live software demos) */}
            <div className="grid gap-2.5 border-t border-hairline pt-4">
                <div className="flex items-center justify-between gap-2">
                    <div>
                        <p className="text-sm font-medium text-label-1">{__('Live quick polls (overlay)')}</p>
                        <p className="text-xs text-muted-foreground">{__('Optional quick polls the agent can pop over the screen during a live demo.')}</p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={addLivePoll} data-testid="add-live-poll-btn">
                        <MessageSquarePlus className="size-3.5" />{__('Add quick poll')}
                    </Button>
                </div>
                {livePolls.length > 0 && (
                    <div className="grid gap-2.5">
                        {livePolls.map((p, idx) => (
                            <div key={p.id || idx} className="grid gap-2 rounded-xl border border-hairline bg-surface p-3.5">
                                <div className="flex items-center gap-2">
                                    <Input
                                        value={p.question || ''}
                                        onChange={(e) => setMeta((m) => ({
                                            ...m,
                                            live_polls: (m.live_polls || []).map((x, j) => (j === idx ? { ...x, question: e.target.value } : x)),
                                        }))}
                                        placeholder={__('Poll question')}
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="text-destructive"
                                        onClick={() => setMeta((m) => ({
                                            ...m,
                                            live_polls: (m.live_polls || []).filter((_, j) => j !== idx),
                                        }))}
                                        aria-label={__('Delete')}
                                    >
                                        <Trash2 className="size-4" />
                                    </Button>
                                </div>
                                <Textarea
                                    rows={2}
                                    value={(p.options || []).join('\n')}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        live_polls: (m.live_polls || []).map((x, j) => (j === idx ? { ...x, options: e.target.value.split('\n') } : x)),
                                    }))}
                                    placeholder={__('One option per line')}
                                />
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {/* Smart Links */}
            <div className="grid gap-2.5 border-t border-hairline pt-4">
                <div className="flex items-center justify-between gap-2">
                    <p className="flex items-center gap-1.5 text-sm font-medium text-label-1">
                        <Link2 className="size-4 text-primary" />{__('Smart links shared during the call')}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setMeta((m) => ({
                            ...m,
                            smart_links: [...(m.smart_links || []), { id: uid('link'), label: '', url: '', description: '' }],
                        }))}
                    >
                        <Plus className="size-3.5" />{__('Add smart link')}
                    </Button>
                </div>
                {(meta.smart_links || []).length > 0 && (
                    <div className="grid gap-2">
                        {(meta.smart_links || []).map((lk, idx) => (
                            <div key={lk.id || idx} className="grid gap-2 rounded-lg border border-hairline p-2.5 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_36px]">
                                <Input
                                    value={lk.label || ''}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.map((x, j) => (j === idx ? { ...x, label: e.target.value } : x)),
                                    }))}
                                    placeholder={__('e.g. Start free trial')}
                                />
                                <Input
                                    value={lk.url || ''}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.map((x, j) => (j === idx ? { ...x, url: e.target.value } : x)),
                                    }))}
                                    placeholder="https://app.monproduit.com/signup"
                                />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="text-destructive"
                                    onClick={() => setMeta((m) => ({
                                        ...m,
                                        smart_links: m.smart_links.filter((_, j) => j !== idx),
                                    }))}
                                    aria-label={__('Delete')}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </Card>
    );
}
