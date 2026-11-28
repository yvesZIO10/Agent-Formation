import {
    CheckCircle2, ExternalLink, FileVideo, Image as ImageIcon, MessageSquarePlus, Play, Quote, Sparkles,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { Button } from '../ui/button';

export const SLIDE_THEMES = [
    {
        id: 'editorial_light',
        label: () => __('Editorial light'),
        swatch: 'linear-gradient(135deg, #ffffff 0%, #f1f5f9 100%)',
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
                cardClass: 'border-white/12 bg-white/6 backdrop-blur-sm',
                titleClass: 'text-white',
                bodyClass: 'text-slate-200/90',
                mutedClass: 'text-slate-400',
            };
        case 'brand_gradient':
            return {
                dark: true,
                accent,
                bgStyle: { background: `radial-gradient(125% 120% at 0% 0%, ${accent} 0%, ${darkAccent} 68%, #0a141c 100%)` },
                cardClass: 'border-white/18 bg-white/10 backdrop-blur-md',
                titleClass: 'text-white',
                bodyClass: 'text-white/90',
                mutedClass: 'text-white/70',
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
                cardClass: 'border-stone-300/70 bg-white/80',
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
                cardClass: 'border-slate-200/80 bg-slate-50/80',
                titleClass: 'text-slate-900',
                bodyClass: 'text-slate-600',
                mutedClass: 'text-slate-500',
            };
    }
}

function SlideBlockView({
    block,
    slideId,
    theme,
    tutorialsMap,
    mode,
    selected,
    onSelect,
    videoRef,
    polls,
    onVotePoll,
    onOpenLink,
    fallbackCta,
}) {
    const isThumb = mode === 'thumb';
    const isStudio = mode === 'studio';
    const isDark = theme.dark;

    const wrapProps = isStudio ? {
        onClick: (e) => {
            e.stopPropagation();
            onSelect?.(block.id);
        },
        className: cn(
            'group/blk relative cursor-pointer rounded-xl transition-all',
            selected ? 'ring-2 ring-primary ring-offset-2 ring-offset-transparent' : 'hover:ring-1 hover:ring-primary/50',
        ),
    } : {};

    if (block.type === 'heading') {
        const sizeCls = block.size === 'lg'
            ? (isThumb ? 'text-[10px]' : 'text-xl sm:text-2xl')
            : block.size === 'sm'
                ? (isThumb ? 'text-[7px]' : 'text-sm sm:text-base')
                : (isThumb ? 'text-[8px]' : 'text-base sm:text-lg');
        return (
            <div {...wrapProps}>
                <h3 className={cn('font-semibold tracking-tight', sizeCls, theme.titleClass)}>
                    {block.text || __('Heading block')}
                </h3>
            </div>
        );
    }

    if (block.type === 'text') {
        return (
            <div {...wrapProps}>
                <p className={cn(isThumb ? 'line-clamp-3 text-[6px] leading-tight' : 'whitespace-pre-line text-sm leading-relaxed sm:text-[15px]', theme.bodyClass)}>
                    {block.text || __('Add narrative copy here…')}
                </p>
            </div>
        );
    }

    if (block.type === 'bullets') {
        const items = (block.items || []).filter(Boolean);
        return (
            <div {...wrapProps}>
                <ul className={cn('grid', isThumb ? 'gap-0.5 text-[6px]' : 'gap-2.5 text-sm sm:text-[15px]', theme.bodyClass)}>
                    {(items.length > 0 ? items : [__('Key point')]).map((item, i) => (
                        <li key={i} className="flex items-start gap-2.5">
                            <span
                                className={cn('shrink-0 rounded-full', isThumb ? 'mt-0.5 size-1' : 'mt-2 size-2')}
                                style={{ backgroundColor: isDark ? '#ffffff' : theme.accent }}
                            />
                            <span className={isThumb ? 'line-clamp-1' : 'leading-snug'}>{item}</span>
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
                <div className={cn('grid gap-2.5', items.length === 1 ? 'grid-cols-1' : items.length === 2 ? 'grid-cols-2' : 'grid-cols-3')}>
                    {items.map((m, i) => (
                        <div key={i} className={cn('rounded-xl border', isThumb ? 'p-1' : 'p-3.5 sm:p-4', theme.cardClass)}>
                            <p
                                className={cn('font-bold tracking-tight tabular-nums', isThumb ? 'text-[9px]' : 'text-2xl sm:text-3xl')}
                                style={{ color: isDark ? '#ffffff' : theme.accent }}
                            >
                                {m.value || '—'}
                            </p>
                            <p className={cn('mt-0.5', isThumb ? 'truncate text-[5px]' : 'text-xs leading-snug', theme.mutedClass)}>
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
                <div className={cn('overflow-hidden rounded-xl border', isDark ? 'border-white/15 bg-black/50' : 'border-slate-200 bg-slate-950')}>
                    {mode === 'live' && playableUrl ? (
                        <video
                            ref={videoRef}
                            src={playableUrl}
                            poster={poster || undefined}
                            controls
                            playsInline
                            className="aspect-video w-full bg-black object-contain"
                        />
                    ) : poster ? (
                        <div className="relative aspect-video w-full overflow-hidden bg-slate-950">
                            <img src={poster} alt={label} className="size-full object-cover opacity-90" />
                            <div className="absolute inset-0 flex items-center justify-center bg-black/25">
                                <span className={cn('grid place-items-center rounded-full bg-white/95 text-slate-900 shadow-lg', isThumb ? 'size-4' : 'size-12')}>
                                    <Play className={cn(isThumb ? 'size-2' : 'size-5 translate-x-0.5')} />
                                </span>
                            </div>
                            {!isThumb && (
                                <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/75 to-transparent px-3 py-2 text-xs font-medium text-white">
                                    {label}
                                </div>
                            )}
                        </div>
                    ) : (
                        <div className={cn('grid aspect-video w-full place-items-center gap-1.5 p-3 text-center', isDark ? 'text-white/60' : 'text-slate-400')}>
                            <FileVideo className={isThumb ? 'size-3' : 'size-7'} />
                            {!isThumb && <p className="text-xs">{__('Pick a video from your library in the right inspector')}</p>}
                        </div>
                    )}
                </div>
                {!isThumb && block.caption && (
                    <p className={cn('mt-1.5 text-xs', theme.mutedClass)}>{block.caption}</p>
                )}
            </div>
        );
    }

    if (block.type === 'image') {
        return (
            <div {...wrapProps}>
                <div className={cn('overflow-hidden rounded-xl border', isDark ? 'border-white/15 bg-white/5' : 'border-slate-200 bg-slate-100')}>
                    {block.url ? (
                        <img
                            src={block.url}
                            alt={block.caption || ''}
                            className={cn('aspect-video w-full', block.fit === 'contain' ? 'object-contain bg-black/5' : 'object-cover')}
                        />
                    ) : (
                        <div className={cn('grid aspect-video w-full place-items-center gap-1.5 p-3 text-center', theme.mutedClass)}>
                            <ImageIcon className={isThumb ? 'size-3' : 'size-7'} />
                            {!isThumb && <p className="text-xs">{__('Add an image URL in the inspector')}</p>}
                        </div>
                    )}
                </div>
                {!isThumb && block.caption && (
                    <p className={cn('mt-1.5 text-xs', theme.mutedClass)}>{block.caption}</p>
                )}
            </div>
        );
    }

    if (block.type === 'quote') {
        return (
            <div {...wrapProps}>
                <blockquote className={cn('rounded-xl border', isThumb ? 'p-1.5 text-[5px]' : 'p-4 text-sm', theme.cardClass)}>
                    {!isThumb && <Quote className="mb-1.5 size-4 opacity-50" style={{ color: isDark ? '#ffffff' : theme.accent }} />}
                    <p className={cn('italic leading-relaxed', theme.titleClass)}>
                        {block.text || __('Key takeaway or customer testimonial…')}
                    </p>
                    {!isThumb && block.author && (
                        <footer className={cn('mt-2 text-xs font-medium', theme.mutedClass)}>— {block.author}</footer>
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
                <div className={cn('grid gap-2.5 rounded-xl border', isThumb ? 'p-1.5' : 'p-4', theme.cardClass)}>
                    <div className="flex items-center gap-2">
                        <MessageSquarePlus className={cn('shrink-0', isThumb ? 'size-2.5' : 'size-4')} style={{ color: isDark ? '#ffffff' : theme.accent }} />
                        <p className={cn('font-semibold', isThumb ? 'truncate text-[6px]' : 'text-sm', theme.titleClass)}>
                            {block.question || __('Interactive poll question')}
                        </p>
                    </div>
                    <div className={cn('grid', isThumb ? 'gap-0.5' : 'gap-2')}>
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
                                        'relative overflow-hidden rounded-lg border text-left transition-colors',
                                        isThumb ? 'px-1.5 py-0.5 text-[5px]' : 'px-3 py-2 text-xs sm:text-sm',
                                        isDark
                                            ? (mine ? 'border-white/70 bg-white/20 text-white' : 'border-white/15 bg-white/6 text-white/90 hover:bg-white/12')
                                            : (mine ? 'border-primary bg-primary/10 font-medium text-slate-900' : 'border-slate-200 bg-white text-slate-800 hover:bg-slate-50'),
                                    )}
                                >
                                    {total > 0 && !isThumb && (
                                        <span
                                            aria-hidden
                                            className="pointer-events-none absolute inset-y-0 left-0 opacity-20 transition-[width] duration-300"
                                            style={{ width: `${pct}%`, backgroundColor: isDark ? '#ffffff' : theme.accent }}
                                        />
                                    )}
                                    <div className="relative z-10 flex items-center justify-between gap-2">
                                        <span className="truncate">{opt}</span>
                                        {total > 0 && !isThumb && (
                                            <span className="shrink-0 tabular-nums text-[11px] opacity-80">{pct}%</span>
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
                <div className={cn('flex flex-wrap items-center justify-between gap-3 rounded-xl border', isThumb ? 'p-1.5' : 'p-4', theme.cardClass)}>
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-1.5">
                            <Sparkles className={cn('shrink-0', isThumb ? 'size-2' : 'size-4')} style={{ color: isDark ? '#ffffff' : theme.accent }} />
                            <p className={cn('font-semibold', isThumb ? 'truncate text-[6px]' : 'text-sm', theme.titleClass)}>{label}</p>
                        </div>
                        {!isThumb && block.description && (
                            <p className={cn('mt-0.5 text-xs', theme.mutedClass)}>{block.description}</p>
                        )}
                    </div>
                    {!isThumb && (
                        <Button
                            type="button"
                            size="sm"
                            disabled={mode !== 'live' || !url}
                            onClick={() => mode === 'live' && url && onOpenLink?.({ id: `slide_cta_${block.id}`, label, url, description: block.description || '' })}
                            style={isDark ? { backgroundColor: '#ffffff', color: '#0f172a' } : { backgroundColor: theme.accent, color: '#ffffff' }}
                        >
                            <ExternalLink className="size-3.5" />{label}
                        </Button>
                    )}
                </div>
            </div>
        );
    }

    return null;
}

/**
 * Shared 16:9 Canva-like visual slide renderer used identically in the Studio editor,
 * left thumbnail rail (`mode="thumb"`), and the prospect's Live Room (`mode="live"`).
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
    const model = normalizeSlideForCanvas(slide);
    const theme = themeStyleFor(model.theme, model.accent || company?.accent);
    const isThumb = mode === 'thumb';
    const isHero = model.layout === 'hero';
    const isFullMedia = model.layout === 'full_media';
    const isSplit = model.layout === 'split_media' || model.layout === 'comparison';
    const isCards = model.layout === 'cards_grid';

    const mainBlocks = model.blocks.filter((b) => b.slot !== 'media');
    const mediaBlocks = model.blocks.filter((b) => b.slot === 'media');
    const allBlocks = model.blocks;

    const renderBlock = (blk, idx) => (
        <SlideBlockView
            key={blk.id || idx}
            block={blk}
            slideId={model.id}
            theme={theme}
            tutorialsMap={tutorialsMap}
            mode={mode}
            selected={selectedBlockId === blk.id}
            onSelect={onSelectBlock}
            videoRef={videoRef}
            polls={polls}
            onVotePoll={onVotePoll}
            onOpenLink={onOpenLink}
            fallbackCta={fallbackCta}
        />
    );

    return (
        <div
            className={cn(
                'relative flex aspect-video w-full flex-col overflow-hidden select-none',
                isThumb ? 'rounded-md' : 'rounded-2xl border border-hairline shadow-float select-text',
                className,
            )}
            style={theme.bgStyle}
            onClick={() => mode === 'studio' && onSelectBlock?.(null)}
            data-testid={isThumb ? 'slide-thumb-canvas' : 'rich-slide-canvas'}
        >
            {/* Split contrast architectural backdrop */}
            {theme.splitDarkLeft && (
                <div
                    aria-hidden
                    className="pointer-events-none absolute inset-y-0 left-0 w-[44%]"
                    style={theme.leftStyle}
                />
            )}

            {/* Subtle top brand bar */}
            {!isThumb && (
                <div className="relative z-10 flex shrink-0 items-center justify-between gap-3 px-6 pt-5 sm:px-8 sm:pt-6">
                    <div className="flex items-center gap-2">
                        {company?.logo_url && (
                            <img
                                src={company.logo_url}
                                alt={company.name || ''}
                                className="h-5 w-auto max-w-20 rounded bg-white/95 object-contain p-0.5"
                            />
                        )}
                        {model.eyebrow && (
                            <span
                                className={cn(
                                    'inline-flex items-center rounded-full px-2.5 py-0.5 text-[10px] font-semibold tracking-wider uppercase',
                                    theme.dark || theme.splitDarkLeft ? 'bg-white/15 text-white' : 'bg-black/6 text-slate-700',
                                )}
                            >
                                {model.eyebrow}
                            </span>
                        )}
                    </div>
                    {company?.name && (
                        <span className={cn('text-[11px] font-medium', theme.dark ? 'text-white/55' : 'text-slate-400')}>
                            {company.name}
                        </span>
                    )}
                </div>
            )}

            {/* Main slide body */}
            <div
                className={cn(
                    'relative z-10 flex min-h-0 flex-1 flex-col justify-center overflow-hidden',
                    isThumb ? 'p-2.5' : 'px-6 py-4 sm:px-8 sm:py-6',
                )}
            >
                {isHero ? (
                    <div className={cn('mx-auto grid w-full max-w-2xl justify-items-center text-center', isThumb ? 'gap-1' : 'gap-4')}>
                        {model.eyebrow && isThumb && (
                            <span className="text-[4px] font-bold tracking-wider uppercase opacity-75">{model.eyebrow}</span>
                        )}
                        <h2 className={cn('font-bold tracking-tight', isThumb ? 'line-clamp-2 text-[10px] leading-tight' : 'text-2xl sm:text-4xl leading-[1.12]', theme.titleClass)}>
                            {model.heading || model.title || __('Untitled slide')}
                        </h2>
                        {model.subheading && (
                            <p className={cn('max-w-xl', isThumb ? 'line-clamp-2 text-[6px]' : 'text-sm sm:text-base leading-relaxed', theme.bodyClass)}>
                                {model.subheading}
                            </p>
                        )}
                        {allBlocks.length > 0 && (
                            <div className={cn('w-full text-left', isThumb ? 'mt-0.5 grid gap-1' : 'mt-2 grid gap-3')}>
                                {allBlocks.map(renderBlock)}
                            </div>
                        )}
                    </div>
                ) : isFullMedia ? (
                    <div className={cn('grid h-full grid-rows-[auto_minmax(0,1fr)]', isThumb ? 'gap-1' : 'gap-3')}>
                        <div>
                            <h2 className={cn('font-bold tracking-tight', isThumb ? 'truncate text-[8px]' : 'text-lg sm:text-2xl', theme.titleClass)}>
                                {model.heading || model.title}
                            </h2>
                            {model.subheading && !isThumb && (
                                <p className={cn('mt-0.5 text-xs sm:text-sm', theme.bodyClass)}>{model.subheading}</p>
                            )}
                        </div>
                        <div className="grid min-h-0 items-center gap-3">
                            {(mediaBlocks.length > 0 ? mediaBlocks : allBlocks).slice(0, 1).map(renderBlock)}
                        </div>
                    </div>
                ) : isSplit ? (
                    <div className={cn('grid h-full items-center', isThumb ? 'grid-cols-2 gap-2' : 'grid-cols-1 gap-6 md:grid-cols-12')}>
                        <div className={cn('grid min-w-0', isThumb ? 'gap-1' : 'gap-3 md:col-span-6', theme.splitDarkLeft ? 'text-white' : '')}>
                            <h2 className={cn(
                                'font-bold tracking-tight',
                                isThumb ? 'line-clamp-2 text-[8px] leading-tight' : 'text-xl sm:text-3xl leading-[1.15]',
                                theme.splitDarkLeft ? 'text-white' : theme.titleClass,
                            )}>
                                {model.heading || model.title}
                            </h2>
                            {model.subheading && (
                                <p className={cn(
                                    isThumb ? 'line-clamp-2 text-[5px]' : 'text-xs sm:text-sm leading-relaxed',
                                    theme.splitDarkLeft ? 'text-slate-200' : theme.bodyClass,
                                )}>
                                    {model.subheading}
                                </p>
                            )}
                            {mainBlocks.length > 0 && (
                                <div className={cn('grid', isThumb ? 'gap-1' : 'gap-3')}>
                                    {mainBlocks.map((b, i) => (
                                        <SlideBlockView
                                            key={b.id || i}
                                            block={b}
                                            slideId={model.id}
                                            theme={theme.splitDarkLeft ? { ...theme, dark: true, titleClass: 'text-white', bodyClass: 'text-slate-200', mutedClass: 'text-slate-300', cardClass: 'border-white/15 bg-white/10' } : theme}
                                            tutorialsMap={tutorialsMap}
                                            mode={mode}
                                            selected={selectedBlockId === b.id}
                                            onSelect={onSelectBlock}
                                            videoRef={videoRef}
                                            polls={polls}
                                            onVotePoll={onVotePoll}
                                            onOpenLink={onOpenLink}
                                            fallbackCta={fallbackCta}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                        <div className={cn('grid min-w-0', isThumb ? 'gap-1' : 'gap-3 md:col-span-6')}>
                            {mediaBlocks.length > 0 ? (
                                mediaBlocks.map(renderBlock)
                            ) : (
                                <div className={cn(
                                    'grid aspect-video place-items-center rounded-xl border border-dashed text-center',
                                    theme.dark ? 'border-white/20 text-white/45' : 'border-slate-300 text-slate-400',
                                )}>
                                    <span className={isThumb ? 'text-[5px]' : 'px-4 text-xs'}>
                                        {__('Add a library video, image or poll to this column')}
                                    </span>
                                </div>
                            )}
                        </div>
                    </div>
                ) : isCards ? (
                    <div className={cn('grid', isThumb ? 'gap-1' : 'gap-4')}>
                        <div>
                            <h2 className={cn('font-bold tracking-tight', isThumb ? 'truncate text-[9px]' : 'text-xl sm:text-3xl', theme.titleClass)}>
                                {model.heading || model.title}
                            </h2>
                            {model.subheading && !isThumb && (
                                <p className={cn('mt-1 text-sm', theme.bodyClass)}>{model.subheading}</p>
                            )}
                        </div>
                        <div className={cn('grid', isThumb ? 'grid-cols-2 gap-1' : 'grid-cols-1 gap-3 sm:grid-cols-2')}>
                            {allBlocks.map((b, i) => (
                                <div key={b.id || i} className={cn('rounded-xl border', isThumb ? 'p-1' : 'p-3.5', theme.cardClass)}>
                                    {renderBlock(b, i)}
                                </div>
                            ))}
                        </div>
                    </div>
                ) : (
                    <div className={cn('mx-auto grid w-full max-w-3xl', isThumb ? 'gap-1' : 'gap-4')}>
                        <div>
                            <h2 className={cn('font-bold tracking-tight', isThumb ? 'truncate text-[9px]' : 'text-2xl sm:text-3xl', theme.titleClass)}>
                                {model.heading || model.title}
                            </h2>
                            {model.subheading && !isThumb && (
                                <p className={cn('mt-1 text-sm', theme.bodyClass)}>{model.subheading}</p>
                            )}
                        </div>
                        {allBlocks.length > 0 && (
                            <div className={cn('grid', isThumb ? 'gap-1' : 'gap-3.5')}>
                                {allBlocks.map(renderBlock)}
                            </div>
                        )}
                    </div>
                )}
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
                                mine ? 'border-primary bg-primary/10 font-medium text-label-1' : 'border-stroke bg-surface hover:bg-fill-1 text-label-1',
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
