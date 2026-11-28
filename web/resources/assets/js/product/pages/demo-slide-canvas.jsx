import { useEffect, useRef, useState } from 'react';
import {
    CheckCircle2, ExternalLink, FileVideo, Image as ImageIcon, MessageSquarePlus, Play, Quote, Sparkles,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';

const CANVAS_W = 960;
const CANVAS_H = 540;

export const SLIDE_THEMES = [
    {
        id: 'editorial_light',
        label: () => __('Editorial light'),
        swatch: 'linear-gradient(135deg, #ffffff 0%, #e2e8f0 100%)',
        dark: false,
    },
    {
        id: 'executive_dark',
        label: () => __('Executive dark'),
        swatch: 'linear-gradient(135deg, #0b1020 0%, #1e293b 100%)',
        dark: true,
    },
    {
        id: 'brand_gradient',
        label: () => __('Brand gradient'),
        swatch: 'linear-gradient(135deg, #1d4b3e 0%, #0f3b5f 100%)',
        dark: true,
    },
    {
        id: 'split_contrast',
        label: () => __('Split contrast'),
        swatch: 'linear-gradient(90deg, #111827 50%, #f8fafc 50%)',
        dark: false,
    },
    {
        id: 'bento_soft',
        label: () => __('Modern bento'),
        swatch: 'linear-gradient(135deg, #eef2f6 0%, #ffffff 100%)',
        dark: false,
    },
    {
        id: 'minimal_paper',
        label: () => __('Minimal paper'),
        swatch: 'linear-gradient(135deg, #faf8f4 0%, #efeae0 100%)',
        dark: false,
    },
];

export const SLIDE_LAYOUTS = [
    { id: 'hero', label: () => __('Hero cover') },
    { id: 'split_media', label: () => __('Split text + media') },
    { id: 'kpi_grid', label: () => __('Key metrics (KPI)') },
    { id: 'cards_grid', label: () => __('Highlights grid') },
    { id: 'full_media', label: () => __('Full-stage media') },
    { id: 'comparison', label: () => __('Before / After') },
    { id: 'freeform', label: () => __('Freeflow blocks') },
];

export function uid(prefix = 'blk') {
    return `${prefix}_${Math.random().toString(36).slice(2, 9)}`;
}

export function createSlideFromTemplate(templateId, demoTitle = '') {
    switch (templateId) {
        case 'hero':
            return {
                kind: 'slide',
                title: __('Welcome & overview'),
                duration_sec: 90,
                speaker_notes: __('Introduce yourself warmly, confirm the prospect context and frame the value proposition.'),
                media_asset_id: null,
                content: {
                    theme: 'brand_gradient',
                    layout: 'hero',
                    accent: null,
                    eyebrow: __('LIVE DEMO'),
                    heading: demoTitle || __('Discover the platform in 10 minutes'),
                    subheading: __('A tailored walkthrough designed around your daily workflow.'),
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('m'),
                            type: 'metrics',
                            slot: 'main',
                            items: [
                                { value: '3×', label: __('Faster execution') },
                                { value: '24/7', label: __('Always available') },
                                { value: '100%', label: __('Tailored to your team') },
                            ],
                        },
                    ],
                },
            };
        case 'split_video':
            return {
                kind: 'slide',
                title: __('Product walkthrough video'),
                duration_sec: 120,
                speaker_notes: __('Play the library video and pause if the prospect has questions.'),
                media_asset_id: null,
                content: {
                    theme: 'editorial_light',
                    layout: 'split_media',
                    accent: null,
                    eyebrow: __('IN ACTION'),
                    heading: __('See the core workflow step by step'),
                    subheading: __('Watch how teams save hours every week.'),
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('b'),
                            type: 'bullets',
                            slot: 'main',
                            items: [
                                __('Setup in under 5 minutes without IT'),
                                __('Real-time visibility for every stakeholder'),
                                __('Built-in guardrails and instant reporting'),
                            ],
                        },
                        {
                            id: uid('v'),
                            type: 'library_video',
                            slot: 'media',
                            media_asset_id: null,
                            title: '',
                            caption: '',
                            autoplay: false,
                        },
                    ],
                },
            };
        case 'kpi':
            return {
                kind: 'slide',
                title: __('Measured impact'),
                duration_sec: 90,
                speaker_notes: __('Connect these figures to the prospect current pain points.'),
                media_asset_id: null,
                content: {
                    theme: 'executive_dark',
                    layout: 'kpi_grid',
                    accent: null,
                    eyebrow: __('IMPACT'),
                    heading: __('Results observed across customer teams'),
                    subheading: __('Tangible gains starting in the first month.'),
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('m'),
                            type: 'metrics',
                            slot: 'main',
                            items: [
                                { value: '-45%', label: __('Manual coordination') },
                                { value: '2 min', label: __('Average onboarding') },
                                { value: '98%', label: __('Team adoption') },
                            ],
                        },
                        {
                            id: uid('q'),
                            type: 'quote',
                            slot: 'main',
                            text: __('We replaced three spreadsheets and cut review delays in half within two weeks.'),
                            author: __('Operations Director'),
                        },
                    ],
                },
            };
        case 'poll_slide':
            return {
                kind: 'slide',
                title: __('Quick audience check'),
                duration_sec: 60,
                speaker_notes: __('Invite the prospect to click their answer so you can tailor the next steps.'),
                media_asset_id: null,
                content: {
                    theme: 'bento_soft',
                    layout: 'split_media',
                    accent: null,
                    eyebrow: __('YOUR CONTEXT'),
                    heading: __('What is your top priority today?'),
                    subheading: __('Select an option so we focus on what matters most to you.'),
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('p'),
                            type: 'poll',
                            slot: 'media',
                            question: __('Which area do you want to improve first?'),
                            options: [
                                __('Save time on daily operations'),
                                __('Centralize team workflows'),
                                __('Compare pricing & integrations'),
                            ],
                        },
                    ],
                },
            };
        case 'closing_cta':
            return {
                kind: 'slide',
                title: __('Next step'),
                duration_sec: 90,
                speaker_notes: __('Summarize key takeaways and invite the prospect to book a call or start a trial.'),
                media_asset_id: null,
                content: {
                    theme: 'brand_gradient',
                    layout: 'hero',
                    accent: null,
                    eyebrow: __('NEXT STEP'),
                    heading: __('Ready to test it with your team?'),
                    subheading: __('Launch your sandbox or schedule a tailored session with our team.'),
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('c'),
                            type: 'cta',
                            slot: 'main',
                            label: __('Book a call with our team'),
                            url: '',
                            description: __('15-minute tailored setup · No commitment'),
                        },
                    ],
                },
            };
        default:
            return {
                kind: 'slide',
                title: __('Key feature'),
                duration_sec: 90,
                speaker_notes: '',
                media_asset_id: null,
                content: {
                    theme: 'editorial_light',
                    layout: 'split_media',
                    accent: null,
                    eyebrow: '',
                    heading: __('New visual slide'),
                    subheading: '',
                    bullets: [],
                    highlight: '',
                    blocks: [
                        {
                            id: uid('b'),
                            type: 'bullets',
                            slot: 'main',
                            items: [
                                __('Key point #1'),
                                __('Key point #2'),
                            ],
                        },
                    ],
                },
            };
    }
}

/**
 * Converts both rich Canva-like slides AND legacy slides (`tutorial_video`, `poll`, `cta`, plain `slide`)
 * into a unified visual presentation model without losing backward compatibility.
 */
export function normalizeSlideForCanvas(slide) {
    if (!slide) {
        return {
            id: 'empty',
            title: '',
            theme: 'editorial_light',
            layout: 'split_media',
            accent: null,
            eyebrow: '',
            heading: '',
            subheading: '',
            blocks: [],
        };
    }

    const c = slide.content || {};
    const hasRich = Array.isArray(c.blocks) || Boolean(c.theme) || Boolean(c.layout);

    if (slide.kind === 'tutorial_video' && !hasRich) {
        return {
            id: slide.id,
            title: slide.title,
            theme: 'executive_dark',
            layout: 'full_media',
            accent: null,
            eyebrow: __('PRODUCT VIDEO'),
            heading: slide.title || '',
            subheading: '',
            blocks: [
                {
                    id: 'legacy_video',
                    type: 'library_video',
                    slot: 'media',
                    media_asset_id: slide.media_asset_id || null,
                    video_url: slide.video_url || null,
                    title: slide.title || '',
                    caption: '',
                },
            ],
        };
    }

    if (slide.kind === 'poll' && !hasRich) {
        return {
            id: slide.id,
            title: slide.title,
            theme: 'bento_soft',
            layout: 'hero',
            accent: null,
            eyebrow: __('LIVE POLL'),
            heading: c.question || slide.title || '',
            subheading: '',
            blocks: [
                {
                    id: 'legacy_poll',
                    type: 'poll',
                    slot: 'main',
                    legacySlideId: slide.id,
                    question: c.question || slide.title || '',
                    options: Array.isArray(c.options) ? c.options : [],
                },
            ],
        };
    }

    if (slide.kind === 'cta' && !hasRich) {
        return {
            id: slide.id,
            title: slide.title,
            theme: 'brand_gradient',
            layout: 'hero',
            accent: null,
            eyebrow: __('NEXT STEP'),
            heading: c.heading || slide.title || '',
            subheading: c.body || '',
            blocks: [
                {
                    id: 'legacy_cta',
                    type: 'cta',
                    slot: 'main',
                    label: c.button_label || __('Continue'),
                    url: c.button_url || '',
                    description: '',
                },
            ],
        };
    }

    const blocks = [];
    if (Array.isArray(c.blocks)) {
        blocks.push(...c.blocks);
    } else {
        if (Array.isArray(c.bullets) && c.bullets.filter(Boolean).length > 0) {
            blocks.push({ id: 'legacy_bullets', type: 'bullets', slot: 'main', items: c.bullets.filter(Boolean) });
        }
        if (c.highlight) {
            blocks.push({ id: 'legacy_highlight', type: 'quote', slot: 'main', text: c.highlight, author: '' });
        }
        if (slide.media_asset_id || slide.video_url) {
            blocks.push({
                id: 'legacy_media',
                type: 'library_video',
                slot: 'media',
                media_asset_id: slide.media_asset_id || null,
                video_url: slide.video_url || null,
                title: slide.title || '',
            });
        }
    }

    return {
        id: slide.id,
        title: slide.title || '',
        theme: c.theme || 'editorial_light',
        layout: c.layout || (blocks.some((b) => b.slot === 'media') ? 'split_media' : 'freeform'),
        accent: c.accent || null,
        eyebrow: c.eyebrow || '',
        heading: c.heading || slide.title || '',
        subheading: c.subheading || '',
        blocks,
    };
}

function darkenHex(hex, factor = 0.62) {
    if (!/^#[0-9a-f]{6}$/i.test(hex || '')) return '#123128';
    const r = Math.round(parseInt(hex.slice(1, 3), 16) * factor);
    const g = Math.round(parseInt(hex.slice(3, 5), 16) * factor);
    const b = Math.round(parseInt(hex.slice(5, 7), 16) * factor);
    return `#${[r, g, b].map((n) => Math.max(0, Math.min(255, n)).toString(16).padStart(2, '0')).join('')}`;
}

function themeStyleFor(themeId, accentHex) {
    const accent = /^#[0-9a-f]{6}$/i.test(accentHex || '') ? accentHex : '#1d4b3e';
    const darkAccent = darkenHex(accent, 0.56);
    switch (themeId) {
        case 'executive_dark':
            return {
                dark: true,
                accent,
                bgStyle: { background: `radial-gradient(120% 100% at 100% 0%, ${darkAccent} 0%, #0b1020 55%, #070a14 100%)` },
                cardClass: 'border-white/14 bg-white/7 backdrop-blur-sm',
                titleClass: 'text-white',
                bodyClass: 'text-slate-200/90',
                mutedClass: 'text-slate-300/80',
            };
        case 'brand_gradient':
            return {
                dark: true,
                accent,
                bgStyle: { background: `radial-gradient(125% 120% at 0% 0%, ${accent} 0%, ${darkAccent} 68%, #0a141c 100%)` },
                cardClass: 'border-white/18 bg-white/10 backdrop-blur-md',
                titleClass: 'text-white',
                bodyClass: 'text-white/90',
                mutedClass: 'text-white/75',
            };
        case 'bento_soft':
            return {
                dark: false,
                accent,
                bgStyle: { background: 'linear-gradient(160deg, #f3f5f8 0%, #e9eef5 100%)' },
                cardClass: 'border-slate-200/90 bg-white shadow-sm',
                titleClass: 'text-slate-900',
                bodyClass: 'text-slate-600',
                mutedClass: 'text-slate-500',
            };
        case 'minimal_paper':
            return {
                dark: false,
                accent,
                bgStyle: { background: 'linear-gradient(180deg, #fbf9f5 0%, #f4efe6 100%)' },
                cardClass: 'border-stone-300/70 bg-white/85',
                titleClass: 'text-stone-900',
                bodyClass: 'text-stone-600',
                mutedClass: 'text-stone-500',
            };
        case 'split_contrast':
            return {
                dark: false,
                accent,
                bgStyle: { background: '#ffffff' },
                cardClass: 'border-slate-200 bg-slate-50',
                titleClass: 'text-slate-900',
                bodyClass: 'text-slate-600',
                mutedClass: 'text-slate-500',
                splitDarkLeft: true,
                leftStyle: { background: `linear-gradient(165deg, #0f172a 0%, ${darkAccent} 100%)` },
            };
        default: // editorial_light
            return {
                dark: false,
                accent,
                bgStyle: { background: 'radial-gradient(95% 85% at 100% 0%, rgba(29,75,62,0.06) 0%, #ffffff 60%)' },
                cardClass: 'border-slate-200/80 bg-slate-50/85',
                titleClass: 'text-slate-900',
                bodyClass: 'text-slate-600',
                mutedClass: 'text-slate-500',
            };
    }
}

/** Graceful video poster that never renders a broken browser image icon. */
function SafePosterImage({ src, alt, className }) {
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        setFailed(false);
    }, [src]);

    if (!src || failed) {
        return null;
    }
    return <img src={src} alt={alt || ''} onError={() => setFailed(true)} className={className} />;
}

/** Canonical 960×540 block view — scales proportionally with the entire slide artboard. */
function SlideBlockView({
    block,
    slideId,
    theme,
    tutorialsMap,
    mode,
    dense,
    selected,
    onSelect,
    videoRef,
    polls,
    onVotePoll,
    onOpenLink,
    fallbackCta,
}) {
    const isStudio = mode === 'studio';
    const isDark = theme.dark;

    const wrapProps = isStudio ? {
        onClick: (e) => {
            e.stopPropagation();
            onSelect?.(block.id);
        },
        className: cn(
            'relative cursor-pointer rounded-2xl transition-shadow',
            selected ? 'ring-[3px] ring-primary ring-offset-2 ring-offset-transparent' : 'hover:ring-2 hover:ring-primary/55',
        ),
    } : {};

    if (block.type === 'heading') {
        const sizeCls = block.size === 'lg' ? 'text-[26px]' : block.size === 'sm' ? 'text-[17px]' : 'text-[21px]';
        return (
            <div {...wrapProps}>
                <h3 className={cn('font-semibold leading-snug tracking-tight', sizeCls, theme.titleClass)}>
                    {block.text || __('Heading block')}
                </h3>
            </div>
        );
    }

    if (block.type === 'text') {
        return (
            <div {...wrapProps}>
                <p className={cn('whitespace-pre-line leading-relaxed', dense ? 'text-[15px]' : 'text-[17px]', theme.bodyClass)}>
                    {block.text || __('Add narrative copy here…')}
                </p>
            </div>
        );
    }

    if (block.type === 'bullets') {
        const items = (block.items || []).filter(Boolean);
        return (
            <div {...wrapProps}>
                <ul className={cn('grid', dense ? 'gap-2 text-[15px]' : 'gap-3 text-[17px]', theme.bodyClass)}>
                    {(items.length > 0 ? items : [__('Key point')]).map((item, i) => (
                        <li key={i} className="flex items-start gap-3">
                            <span
                                className="mt-2 size-2 shrink-0 rounded-full"
                                style={{ backgroundColor: isDark ? '#ffffff' : theme.accent }}
                            />
                            <span className="leading-snug">{item}</span>
                        </li>
                    ))}
                </ul>
            </div>
        );
    }

    if (block.type === 'metrics') {
        const items = Array.isArray(block.items) && block.items.length > 0
            ? block.items
            : [{ value: '3×', label: __('Metric') }];
        return (
            <div {...wrapProps}>
                <div className={cn('grid gap-3', items.length === 1 ? 'grid-cols-1' : items.length === 2 ? 'grid-cols-2' : 'grid-cols-3')}>
                    {items.map((m, i) => (
                        <div key={i} className={cn('rounded-2xl border', dense ? 'px-4 py-3' : 'px-5 py-4', theme.cardClass)}>
                            <p
                                className={cn('font-bold tracking-tight tabular-nums', dense ? 'text-[26px] leading-tight' : 'text-[34px] leading-tight')}
                                style={{ color: isDark ? '#ffffff' : theme.accent }}
                            >
                                {m.value || '—'}
                            </p>
                            <p className={cn('mt-1 text-[13px] leading-snug', theme.mutedClass)}>
                                {m.label}
                            </p>
                        </div>
                    ))}
                </div>
            </div>
        );
    }

    if (block.type === 'library_video') {
        const tut = block.media_asset_id && tutorialsMap ? tutorialsMap.get(block.media_asset_id) : null;
        const poster = block.poster_url || tut?.poster_url || null;
        const playableUrl = block.video_url || null;
        const label = block.title || tut?.title || __('Library video');

        return (
            <div {...wrapProps}>
                <div className={cn('overflow-hidden rounded-2xl border', isDark ? 'border-white/18 bg-black/55' : 'border-slate-200 bg-slate-950')}>
                    {mode === 'live' && playableUrl ? (
                        <video
                            ref={videoRef}
                            src={playableUrl}
                            poster={poster || undefined}
                            controls
                            playsInline
                            className="aspect-video w-full bg-black object-contain"
                        />
                    ) : (
                        <div className="relative aspect-video w-full overflow-hidden bg-slate-900">
                            <SafePosterImage src={poster} alt={label} className="size-full object-cover opacity-90" />
                            <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-black/25 p-4 text-center">
                                <span className="grid size-14 place-items-center rounded-full bg-white/95 text-slate-900 shadow-lg">
                                    {block.media_asset_id ? <Play className="size-6 translate-x-0.5" /> : <FileVideo className="size-6 text-slate-500" />}
                                </span>
                                {!block.media_asset_id && (
                                    <p className="max-w-[260px] text-[13px] font-medium text-white/85">
                                        {__('Pick a video from your library in the right inspector')}
                                    </p>
                                )}
                            </div>
                            {block.media_asset_id && (
                                <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/80 to-transparent px-4 py-2.5 text-[13px] font-medium text-white">
                                    {label}
                                </div>
                            )}
                        </div>
                    )}
                </div>
                {block.caption && (
                    <p className={cn('mt-2 text-[13px]', theme.mutedClass)}>{block.caption}</p>
                )}
            </div>
        );
    }

    if (block.type === 'image') {
        return (
            <div {...wrapProps}>
                <div className={cn('overflow-hidden rounded-2xl border', isDark ? 'border-white/18 bg-white/6' : 'border-slate-200 bg-slate-100')}>
                    {block.url ? (
                        <img
                            src={block.url}
                            alt={block.caption || ''}
                            className={cn('aspect-video w-full', block.fit === 'contain' ? 'bg-black/5 object-contain' : 'object-cover')}
                        />
                    ) : (
                        <div className={cn('grid aspect-video w-full place-items-center gap-2 p-4 text-center', theme.mutedClass)}>
                            <ImageIcon className="size-8" />
                            <p className="text-[13px]">{__('Add an image URL in the inspector')}</p>
                        </div>
                    )}
                </div>
                {block.caption && (
                    <p className={cn('mt-2 text-[13px]', theme.mutedClass)}>{block.caption}</p>
                )}
            </div>
        );
    }

    if (block.type === 'quote') {
        return (
            <div {...wrapProps}>
                <blockquote className={cn('rounded-2xl border', dense ? 'p-4 text-[14px]' : 'p-5 text-[16px]', theme.cardClass)}>
                    <Quote className="mb-1.5 size-5 opacity-50" style={{ color: isDark ? '#ffffff' : theme.accent }} />
                    <p className={cn('italic leading-relaxed', theme.titleClass)}>
                        {block.text || __('Key takeaway or customer testimonial…')}
                    </p>
                    {block.author && (
                        <footer className={cn('mt-2 text-[13px] font-medium', theme.mutedClass)}>— {block.author}</footer>
                    )}
                </blockquote>
            </div>
        );
    }

    if (block.type === 'poll') {
        const pollKey = block.legacySlideId ? block.legacySlideId : `slide:${slideId}:${block.id}`;
        const tally = polls?.[pollKey] || null;
        const options = Array.isArray(block.options) && block.options.length > 0
            ? block.options
            : [__('Option A'), __('Option B')];
        const total = tally?.total ?? 0;

        return (
            <div {...wrapProps}>
                <div className={cn('grid gap-2.5 rounded-2xl border p-4', theme.cardClass)}>
                    <div className="flex items-center gap-2">
                        <MessageSquarePlus className="size-4 shrink-0" style={{ color: isDark ? '#ffffff' : theme.accent }} />
                        <p className={cn('text-[15px] font-semibold leading-snug', theme.titleClass)}>
                            {block.question || __('Interactive poll question')}
                        </p>
                    </div>
                    <div className="grid gap-2">
                        {options.map((opt, idx) => {
                            const count = tally?.counts?.[idx] ?? 0;
                            const pct = total > 0 ? Math.round((count / total) * 100) : 0;
                            const mine = tally?.my_vote === idx;
                            return (
                                <button
                                    key={idx}
                                    type="button"
                                    disabled={mode !== 'live'}
                                    onClick={() => mode === 'live' && onVotePoll?.(pollKey, idx, Boolean(block.legacySlideId))}
                                    className={cn(
                                        'relative overflow-hidden rounded-xl border px-3.5 py-2 text-left text-[14px] transition-colors',
                                        isDark
                                            ? (mine ? 'border-white/75 bg-white/20 text-white' : 'border-white/18 bg-white/8 text-white/90 hover:bg-white/14')
                                            : (mine ? 'border-primary bg-primary/10 font-medium text-slate-900' : 'border-slate-200 bg-white text-slate-800 hover:bg-slate-50'),
                                    )}
                                >
                                    {total > 0 && (
                                        <span
                                            aria-hidden
                                            className="pointer-events-none absolute inset-y-0 left-0 opacity-20 transition-[width] duration-300"
                                            style={{ width: `${pct}%`, backgroundColor: isDark ? '#ffffff' : theme.accent }}
                                        />
                                    )}
                                    <div className="relative z-10 flex items-center justify-between gap-2">
                                        <span className="truncate">{opt}</span>
                                        {total > 0 && (
                                            <span className="shrink-0 tabular-nums text-[12px] opacity-80">{pct}%</span>
                                        )}
                                    </div>
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
        );
    }

    if (block.type === 'cta') {
        const label = block.label || fallbackCta?.label || __('Book a call');
        const url = block.url || fallbackCta?.url || '';
        return (
            <div {...wrapProps}>
                <div className={cn('flex items-center justify-between gap-4 rounded-2xl border px-5 py-4', theme.cardClass)}>
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2">
                            <Sparkles className="size-4 shrink-0" style={{ color: isDark ? '#ffffff' : theme.accent }} />
                            <p className={cn('text-[16px] font-semibold', theme.titleClass)}>{label}</p>
                        </div>
                        {block.description && (
                            <p className={cn('mt-0.5 text-[13px]', theme.mutedClass)}>{block.description}</p>
                        )}
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        disabled={mode !== 'live' || !url}
                        onClick={() => mode === 'live' && url && onOpenLink?.({ id: `slide_cta_${block.id}`, label, url, description: block.description || '' })}
                        style={isDark ? { backgroundColor: '#ffffff', color: '#0f172a' } : { backgroundColor: theme.accent, color: '#ffffff' }}
                    >
                        <ExternalLink className="size-3.5" />{label}
                    </Button>
                </div>
            </div>
        );
    }

    return null;
}

/**
 * Shared 16:9 Canva-like visual slide renderer.
 * Always lays out inside a canonical 960×540 artboard and scales proportionally via ResizeObserver
 * (`transform: scale(containerWidth / 960)`), guaranteeing zero text clipping and pixel-faithful
 * WYSIWYG parity across thumbnails, the Studio editor and the prospect's Live Room.
 */
export function SlideCanvas({
    slide,
    company,
    tutorialsMap,
    mode = 'live',
    selectedBlockId = null,
    onSelectBlock = null,
    videoRef = null,
    polls = {},
    onVotePoll = null,
    onOpenLink = null,
    fallbackCta = null,
    className = '',
}) {
    const outerRef = useRef(null);
    const [scale, setScale] = useState(mode === 'thumb' ? 0.16 : 0.7);

    useEffect(() => {
        const el = outerRef.current;
        if (!el) return undefined;
        const measure = () => {
            const w = el.getBoundingClientRect().width;
            if (w > 10) {
                setScale(w / CANVAS_W);
            }
        };
        measure();
        if (typeof ResizeObserver === 'undefined') {
            window.addEventListener('resize', measure);
            return () => window.removeEventListener('resize', measure);
        }
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    }, []);

    const model = normalizeSlideForCanvas(slide);
    const theme = themeStyleFor(model.theme, model.accent || company?.accent);
    const isThumb = mode === 'thumb';

    const mainBlocks = model.blocks.filter((b) => b.slot !== 'media');
    const mediaBlocks = model.blocks.filter((b) => b.slot === 'media');
    const allBlocks = model.blocks;

    // Smart auto-split: if a Hero or Freeform slide has media blocks alongside text/metrics, split into 2 clean columns so nothing overflows vertically.
    const autoSplit = (model.layout === 'hero' || model.layout === 'freeform') && mediaBlocks.length > 0;
    const effectiveLayout = autoSplit ? 'split_media' : model.layout;
    const isHero = effectiveLayout === 'hero';
    const isFullMedia = effectiveLayout === 'full_media';
    const isSplit = effectiveLayout === 'split_media' || effectiveLayout === 'comparison';
    const isCards = effectiveLayout === 'cards_grid';
    const dense = allBlocks.length >= 2;

    const renderBlock = (blk, idx, overrideTheme = null) => (
        <SlideBlockView
            key={blk.id || idx}
            block={blk}
            slideId={model.id}
            theme={overrideTheme || theme}
            tutorialsMap={tutorialsMap}
            mode={mode}
            dense={dense}
            selected={selectedBlockId === blk.id}
            onSelect={onSelectBlock}
            videoRef={videoRef}
            polls={polls}
            onVotePoll={onVotePoll}
            onOpenLink={onOpenLink}
            fallbackCta={fallbackCta}
        />
    );

    const darkLeftTheme = theme.splitDarkLeft
        ? { ...theme, dark: true, titleClass: 'text-white', bodyClass: 'text-slate-200', mutedClass: 'text-slate-300', cardClass: 'border-white/15 bg-white/10' }
        : theme;

    return (
        <div
            ref={outerRef}
            className={cn(
                'relative aspect-video w-full overflow-hidden',
                isThumb ? 'pointer-events-none rounded-md select-none' : 'rounded-2xl border border-hairline shadow-float',
                className,
            )}
            onClick={() => mode === 'studio' && onSelectBlock?.(null)}
            data-testid={isThumb ? 'slide-thumb-canvas' : 'rich-slide-canvas'}
        >
            <div
                className="absolute top-0 left-0 flex flex-col overflow-hidden"
                style={{
                    width: CANVAS_W,
                    height: CANVAS_H,
                    transform: `scale(${scale})`,
                    transformOrigin: 'top left',
                    ...theme.bgStyle,
                }}
            >
                {/* Split contrast architectural backdrop */}
                {theme.splitDarkLeft && (
                    <div
                        aria-hidden
                        className="pointer-events-none absolute inset-y-0 left-0 w-[47%]"
                        style={theme.leftStyle}
                    />
                )}

                {/* Canonical top brand bar */}
                <div className="relative z-10 flex shrink-0 items-center justify-between gap-4 px-12 pt-8">
                    <div className="flex items-center gap-3">
                        {company?.logo_url && (
                            <img
                                src={company.logo_url}
                                alt={company.name || ''}
                                className="h-6 w-auto max-w-28 rounded bg-white/95 object-contain p-0.5"
                            />
                        )}
                        {model.eyebrow && (
                            <span
                                className={cn(
                                    'inline-flex items-center rounded-full px-3.5 py-1 text-[11px] font-semibold tracking-wider uppercase',
                                    theme.dark || theme.splitDarkLeft ? 'bg-white/15 text-white' : 'bg-black/6 text-slate-700',
                                )}
                            >
                                {model.eyebrow}
                            </span>
                        )}
                    </div>
                    {company?.name && (
                        <span className={cn('text-[13px] font-medium', theme.dark ? 'text-white/60' : 'text-slate-400')}>
                            {company.name}
                        </span>
                    )}
                </div>

                {/* Canonical 960×540 content area */}
                <div className="relative z-10 flex min-h-0 flex-1 flex-col justify-center px-12 pt-4 pb-10">
                    {isHero ? (
                        <div className={cn('mx-auto grid w-full max-w-[780px] justify-items-center text-center', dense ? 'gap-4' : 'gap-6')}>
                            <div className="grid justify-items-center gap-2.5">
                                <h2 className={cn('font-bold tracking-tight', dense ? 'text-[38px] leading-[1.1]' : 'text-[46px] leading-[1.08]', theme.titleClass)}>
                                    {model.heading || model.title || __('Untitled slide')}
                                </h2>
                                {model.subheading && (
                                    <p className={cn('max-w-[660px] text-[18px] leading-relaxed', theme.bodyClass)}>
                                        {model.subheading}
                                    </p>
                                )}
                            </div>
                            {allBlocks.length > 0 && (
                                <div className={cn('grid w-full text-left', dense ? 'gap-3' : 'gap-4')}>
                                    {allBlocks.map((b, i) => renderBlock(b, i))}
                                </div>
                            )}
                        </div>
                    ) : isFullMedia ? (
                        <div className="grid h-full grid-rows-[auto_minmax(0,1fr)] gap-4">
                            <div>
                                <h2 className={cn('text-[30px] font-bold leading-tight tracking-tight', theme.titleClass)}>
                                    {model.heading || model.title}
                                </h2>
                                {model.subheading && (
                                    <p className={cn('mt-1 text-[16px]', theme.bodyClass)}>{model.subheading}</p>
                                )}
                            </div>
                            <div className="mx-auto flex w-full max-w-[680px] items-center justify-center">
                                {(mediaBlocks.length > 0 ? mediaBlocks : allBlocks).slice(0, 1).map((b, i) => (
                                    <div key={b.id || i} className="w-full">{renderBlock(b, i)}</div>
                                ))}
                            </div>
                        </div>
                    ) : isSplit ? (
                        <div className="grid h-full grid-cols-12 items-center gap-8">
                            <div className={cn('col-span-6 grid min-w-0', dense ? 'gap-3.5' : 'gap-5')}>
                                <div className="grid gap-2">
                                    <h2 className={cn(
                                        'font-bold tracking-tight',
                                        dense ? 'text-[30px] leading-[1.12]' : 'text-[36px] leading-[1.12]',
                                        theme.splitDarkLeft ? 'text-white' : theme.titleClass,
                                    )}>
                                        {model.heading || model.title}
                                    </h2>
                                    {model.subheading && (
                                        <p className={cn(
                                            'text-[16px] leading-relaxed',
                                            theme.splitDarkLeft ? 'text-slate-200' : theme.bodyClass,
                                        )}>
                                            {model.subheading}
                                        </p>
                                    )}
                                </div>
                                {mainBlocks.length > 0 && (
                                    <div className={cn('grid', dense ? 'gap-3' : 'gap-4')}>
                                        {mainBlocks.map((b, i) => renderBlock(b, i, darkLeftTheme))}
                                    </div>
                                )}
                            </div>
                            <div className="col-span-6 grid min-w-0 gap-4">
                                {mediaBlocks.length > 0 ? (
                                    mediaBlocks.map((b, i) => renderBlock(b, i))
                                ) : (
                                    <div className={cn(
                                        'grid aspect-video place-items-center rounded-2xl border-2 border-dashed p-6 text-center',
                                        theme.dark ? 'border-white/25 text-white/55' : 'border-slate-300 text-slate-400',
                                    )}>
                                        <span className="text-[14px]">
                                            {__('Add a library video, image or poll to this column')}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </div>
                    ) : isCards ? (
                        <div className="grid gap-5">
                            <div className="grid gap-1.5">
                                <h2 className={cn('text-[34px] font-bold leading-tight tracking-tight', theme.titleClass)}>
                                    {model.heading || model.title}
                                </h2>
                                {model.subheading && (
                                    <p className={cn('text-[16px]', theme.bodyClass)}>{model.subheading}</p>
                                )}
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                {allBlocks.map((b, i) => (
                                    <div key={b.id || i} className={cn('rounded-2xl border p-4', theme.cardClass)}>
                                        {renderBlock(b, i)}
                                    </div>
                                ))}
                            </div>
                        </div>
                    ) : (
                        <div className="mx-auto grid w-full max-w-[820px] gap-5">
                            <div className="grid gap-1.5">
                                <h2 className={cn('text-[34px] font-bold leading-tight tracking-tight', theme.titleClass)}>
                                    {model.heading || model.title}
                                </h2>
                                {model.subheading && (
                                    <p className={cn('text-[16px]', theme.bodyClass)}>{model.subheading}</p>
                                )}
                            </div>
                            {allBlocks.length > 0 && (
                                <div className={cn('grid', dense ? 'gap-3' : 'gap-4')}>
                                    {allBlocks.map((b, i) => renderBlock(b, i))}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

/** Floating in-stage overlay card when the AI triggers a quick live poll during a live software demo. */
export function LivePollOverlay({ poll, tally, onVote, onDismiss }) {
    if (!poll) return null;
    const total = tally?.total ?? 0;
    return (
        <div
            className="absolute right-4 bottom-4 z-30 w-full max-w-sm rounded-2xl border border-stroke bg-surface/96 p-4 shadow-float backdrop-blur-md"
            data-testid="live-poll-overlay"
        >
            <div className="mb-2.5 flex items-start justify-between gap-2">
                <div className="flex items-center gap-2">
                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-primary">
                        <MessageSquarePlus className="size-3.5" />
                    </span>
                    <p className="text-xs font-semibold text-label-1">{poll.question}</p>
                </div>
                {onDismiss && (
                    <button
                        type="button"
                        onClick={onDismiss}
                        className="text-xs text-label-3 hover:text-label-1"
                        aria-label={__('Close')}
                    >
                        ×
                    </button>
                )}
            </div>
            <div className="grid gap-1.5">
                {(poll.options || []).map((opt, idx) => {
                    const count = tally?.counts?.[idx] ?? 0;
                    const pct = total > 0 ? Math.round((count / total) * 100) : 0;
                    const mine = tally?.my_vote === idx;
                    return (
                        <button
                            key={idx}
                            type="button"
                            onClick={() => onVote?.(poll.poll_key, idx)}
                            className={cn(
                                'relative overflow-hidden rounded-lg border px-3 py-2 text-left text-xs transition-colors',
                                mine ? 'border-primary bg-primary/10 font-medium text-label-1' : 'border-stroke bg-surface text-label-1 hover:bg-fill-1',
                            )}
                        >
                            {total > 0 && (
                                <span
                                    aria-hidden
                                    className="pointer-events-none absolute inset-y-0 left-0 bg-primary/14 transition-[width] duration-300"
                                    style={{ width: `${pct}%` }}
                                />
                            )}
                            <div className="relative z-10 flex items-center justify-between gap-2">
                                <span className="flex items-center gap-1.5">
                                    {mine && <CheckCircle2 className="size-3.5 text-primary" />}
                                    {opt}
                                </span>
                                {total > 0 && <span className="tabular-nums text-[11px] text-label-2">{pct}%</span>}
                            </div>
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
