import { useMemo, useState } from 'react';
import { ArrowRight, Database, FileText, Film, Globe, Lightbulb, Music, Presentation, Search, Send, Sheet, Sparkles, X } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading } from '../common';
import { api, cn, useResource } from '../lib';
import { Button } from '../ui/button';
import { templates } from '../templates';

const SOFTWARE_ICONS = { FileText, Sheet, Presentation, Database, Globe };

export const MEDIUM_LABELS = {
    svg: 'Vectoriel',
    canvas: 'Canvas 2D',
    threejs: '3D Cinéma',
    hybrid_video: 'Vidéo + Motion',
    hybrid_images: 'Illustration',
};

/** Natural Pinterest aspect ratios matching each generated studio WebP thumbnail. */
const THUMB_ASPECT = {
    'morph-ui-states': 'aspect-[3/4]',
    'editorial-paper-ink': 'aspect-[3/4]',
    'swiss-kinetic-type': 'aspect-[4/3]',
    'liquid-glass-refraction': 'aspect-[3/4]',
    'dark-ball-camera-flow': 'aspect-[4/3]',
    'spatial-3d-showcase': 'aspect-square',
    'photo-burst-moodboard': 'aspect-[3/4]',
    'precision-data-story': 'aspect-[4/3]',
    'architectural-blueprint': 'aspect-[4/3]',
    'mobile-handheld-demo': 'aspect-[3/4]',
    'split-screen-contrast': 'aspect-[4/3]',
    'hybrid-cinema-overlay': 'aspect-[16/9]',
    'woodcut-editorial-ink': 'aspect-[3/4]',
    'showreel-metamorphic': 'aspect-square',
};

export function parseSwatch(swatch) {
    if (typeof swatch !== 'string') return ['#18181B', '#F4F4F5', '#2563EB'];
    const list = swatch.split(',').map((s) => s.trim()).filter(Boolean);
    return list.length >= 3 ? list : [list[0] || '#18181B', list[1] || '#F4F4F5', list[2] || '#2563EB'];
}

export function styleThumbnailUrl(style) {
    if (typeof style?.thumbnail === 'string' && style.thumbnail.trim()) {
        return style.thumbnail;
    }
    return `/images/styles/${style?.id}.webp`;
}

/** Studio-rendered photographic / 3D thumbnail for each Style DNA direction. */
export function StyleThumbnail({ style, banner = false, className }) {
    const [c0] = parseSwatch(style?.swatch);
    const aspect = banner ? 'h-56 w-full' : (THUMB_ASPECT[style?.id] || 'aspect-[4/3]');

    return (
        <div
            className={cn('relative w-full overflow-hidden', aspect)}
            style={{ backgroundColor: c0 }}
        >
            <img
                src={styleThumbnailUrl(style)}
                alt={style?.name || ''}
                loading={banner ? 'eager' : 'lazy'}
                decoding="async"
                className={cn('size-full object-cover', className)}
            />
        </div>
    );
}

/** Clean miniature artwork for software tutorial templates when browsing the "Modèles logiciels" category. */
function TemplateArtwork({ software, icon }) {
    const palette = {
        Word: ['#EFF6FF', '#1D4ED8', '#93C5FD'],
        Excel: ['#ECFDF5', '#047857', '#6EE7B7'],
        PowerPoint: ['#FFF7ED', '#C2410C', '#FDBA74'],
        Access: ['#FEF2F2', '#B91C1C', '#FCA5A5'],
    }[software] || ['#F4F4F5', '#18181B', '#A1A1AA'];
    const Icon = SOFTWARE_ICONS[icon] || Globe;

    return (
        <div
            className="relative flex aspect-[4/3] w-full flex-col justify-between overflow-hidden p-5"
            style={{ backgroundColor: palette[0] }}
        >
            <div className="flex items-center justify-between">
                <span
                    className="grid size-10 place-items-center rounded-xl text-white shadow-xs"
                    style={{ backgroundColor: palette[1] }}
                >
                    <Icon className="size-5" />
                </span>
                <span className="rounded-full bg-white/85 px-2.5 py-0.5 text-[11px] font-medium text-neutral-700">
                    {software}
                </span>
            </div>
            <div className="grid gap-1.5 rounded-xl bg-white/92 p-3 shadow-xs">
                <span className="h-2 w-24 rounded-full" style={{ backgroundColor: palette[1], opacity: 0.85 }} />
                <span className="h-1.5 w-36 rounded-full bg-neutral-300" />
                <span className="h-1.5 w-28 rounded-full" style={{ backgroundColor: palette[2] }} />
            </div>
        </div>
    );
}

/**
 * Shared Pinterest-style Masonry Inspiration gallery with real studio-rendered thumbnails,
 * category pills, and Style DNA detail/injection modal.
 */
export function InspirationMasonry({
    workspace,
    onApplyPrompt,
    showHeader = true,
    showSearch = false,
    includeTemplates = true,
    greeting = null,
    bottomPaddingClass = 'pb-12',
    actionLabel = 'Utiliser ce style',
    allowDirectSend = false,
    columnsClass = 'columns-1 gap-4 sm:columns-2 lg:columns-3 xl:columns-4',
}) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/style-references`),
        `style-refs-${workspace.id}`,
    );
    const [category, setCategory] = useState('featured');
    const [query, setQuery] = useState('');
    const [selected, setSelected] = useState(null);
    const [intention, setIntention] = useState('');

    const styles = data?.data || [];
    const categories = data?.categories || [];
    const softwareTemplates = useMemo(() => templates(), []);

    const filteredStyles = useMemo(() => {
        if (category === 'templates') {
            return [];
        }
        const q = query.trim().toLowerCase();
        return styles.filter((s) => {
            if (category !== 'featured' && s.category !== category) {
                return false;
            }
            if (!q) {
                return true;
            }
            const haystack = `${s.name} ${s.category} ${s.tagline} ${(s.best_for || []).join(' ')} ${MEDIUM_LABELS[s.recommended_medium] || ''}`.toLowerCase();
            return haystack.includes(q);
        });
    }, [styles, category, query]);

    const filteredTemplates = useMemo(() => {
        if (!includeTemplates || category !== 'templates') {
            return [];
        }
        const q = query.trim().toLowerCase();
        if (!q) {
            return softwareTemplates;
        }
        return softwareTemplates.filter((t) => `${t.software} ${t.title} ${t.prompt}`.toLowerCase().includes(q));
    }, [includeTemplates, category, query, softwareTemplates]);

    const buildStylePrompt = (style, customIntention) => {
        const cleanIntent = (customIntention || '').trim();
        return cleanIntent
            ? `Crée une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}) — injecte uniquement son style visuel, cinétique et sonore dans mon sujet : ${cleanIntent}`
            : `Je veux créer une vidéo dans la direction artistique « ${style.name} » (réf. style_id: ${style.id}). Voici mon sujet : `;
    };

    const handleLaunch = (style, customIntention, sendImmediately = false) => {
        const prompt = buildStylePrompt(style, customIntention);
        setSelected(null);
        setIntention('');
        onApplyPrompt?.(prompt, { sendImmediately });
    };

    const dnaFields = selected?.style_dna ? [
        ['Concept & fil conducteur', selected.style_dna.concept_pattern],
        ['Palette & surfaces', selected.style_dna.palette_and_surface],
        ['Typographie', selected.style_dna.typography],
        ['Continuité & caméra', selected.style_dna.camera_and_continuity],
        ['Physique du mouvement', selected.style_dna.motion_physics],
        ['Son & musique', selected.style_dna.audio_and_music],
        ['Anti-clichés', selected.style_dna.anti_cliches],
    ].filter(([, v]) => Boolean(v)) : [];

    const categoryPills = [
        { id: 'featured', label: 'À la une' },
        ...categories.map((c) => ({ id: c, label: c })),
        ...(includeTemplates ? [{ id: 'templates', label: 'Modèles logiciels' }] : []),
    ];

    if (loading && !data) {
        return <div className="py-12"><Loading /></div>;
    }
    if (error && !data) {
        return <div className="py-8"><LoadError error={error} retry={reload} /></div>;
    }

    return (
        <div className={cn('flex w-full min-w-0 flex-col gap-4', bottomPaddingClass)} data-testid="style-dna-gallery">
            {showHeader && (
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <Lightbulb className="size-4 text-warning" />
                        <h2 className="text-[15px] font-semibold text-label-1">Inspiration</h2>
                    </div>
                    {greeting && <p className="text-xs text-label-3">{greeting}</p>}
                </div>
            )}

            {/* Category filter bar (Kimi / Pinterest style horizontal pills) */}
            <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                {categoryPills.map((pill) => (
                    <button
                        key={pill.id}
                        type="button"
                        onClick={() => setCategory(pill.id)}
                        data-testid={`style-cat-${pill.id}`}
                        className={cn(
                            'h-8 rounded-full px-3.5 text-sm transition-colors duration-150',
                            category === pill.id
                                ? 'bg-fill-2 font-medium text-label-1'
                                : 'text-label-3 hover:bg-fill-1 hover:text-label-1',
                        )}
                    >
                        {pill.label}
                    </button>
                ))}
                {showSearch && (
                    <div className="relative w-full sm:ml-auto sm:w-56">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2 text-label-3" />
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Filtrer par usage, style…"
                            data-testid="style-search-input"
                            className="h-8 w-full rounded-full border border-stroke bg-surface pr-3 pl-8 text-xs text-label-1 placeholder:text-label-4 focus:border-separator focus:outline-none"
                        />
                    </div>
                )}
            </div>

            {/* Pinterest-style multi-column masonry grid */}
            {category === 'templates' ? (
                <div className={cn('w-full min-w-0', columnsClass)} data-testid="pinterest-masonry">
                    {filteredTemplates.map((t) => (
                        <button
                            key={t.title}
                            type="button"
                            onClick={() => onApplyPrompt?.(t.prompt, { sendImmediately: false })}
                            className="group mb-4 block w-full break-inside-avoid overflow-hidden rounded-2xl border border-hairline bg-surface text-left shadow-[0_1px_4px_rgba(0,0,0,0.04)] transition-all duration-200 hover:-translate-y-0.5 hover:border-separator hover:shadow-[0_12px_28px_rgba(0,0,0,0.09)]"
                        >
                            <TemplateArtwork software={t.software} icon={t.icon} />
                            <div className="grid gap-1 p-3.5">
                                <p className="text-sm font-semibold text-label-1">{t.title}</p>
                                <p className="line-clamp-2 text-xs leading-relaxed text-label-3">{t.prompt}</p>
                            </div>
                        </button>
                    ))}
                </div>
            ) : filteredStyles.length === 0 ? (
                <EmptyState icon={Sparkles} title="Aucune direction ne correspond">
                    Essayez un autre mot-clé ou affichez la sélection « À la une ».
                </EmptyState>
            ) : (
                <div className={cn('w-full min-w-0', columnsClass)} data-testid="pinterest-masonry">
                    {filteredStyles.map((style) => {
                        const colors = parseSwatch(style.swatch);
                        return (
                            <button
                                key={style.id}
                                type="button"
                                onClick={() => { setSelected(style); setIntention(''); }}
                                data-testid={`style-card-${style.id}`}
                                className="group relative mb-4 block w-full break-inside-avoid overflow-hidden rounded-2xl border border-hairline/80 bg-surface text-left shadow-[0_1px_4px_rgba(0,0,0,0.05)] transition-all duration-200 hover:-translate-y-0.5 hover:shadow-[0_16px_34px_rgba(0,0,0,0.14)]"
                            >
                                <StyleThumbnail
                                    style={style}
                                    className="transition-transform duration-500 ease-out group-hover:scale-[1.04]"
                                />

                                {/* Subtle top-right palette swatch dots on hover */}
                                <span
                                    className="pointer-events-none absolute top-3 right-3 inline-flex items-center -space-x-1 rounded-full bg-black/45 p-1.5 opacity-0 backdrop-blur-md transition-opacity duration-200 group-hover:opacity-100"
                                    aria-hidden
                                >
                                    {colors.map((hex, i) => (
                                        <span key={`${hex}-${i}`} className="size-3 rounded-full ring-1 ring-white/85" style={{ backgroundColor: hex }} />
                                    ))}
                                </span>

                                {/* Clean Pinterest-style bottom glass gradient overlay */}
                                <div className="pointer-events-none absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/75 via-black/35 to-transparent px-3.5 pt-10 pb-3 transition-opacity duration-200">
                                    <div className="flex items-end justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="truncate text-[13.5px] font-semibold text-white drop-shadow-xs">
                                                {style.name}
                                            </p>
                                            <p className="truncate text-[11px] text-white/80">
                                                {style.category} · {MEDIUM_LABELS[style.recommended_medium] || style.recommended_medium} · {style.recommended_aspect}
                                            </p>
                                        </div>
                                        <span className="grid size-7 shrink-0 place-items-center rounded-full bg-white/20 text-white opacity-0 backdrop-blur-md transition-all duration-200 group-hover:bg-white group-hover:text-neutral-900 group-hover:opacity-100">
                                            <ArrowRight className="size-3.5" />
                                        </span>
                                    </div>
                                </div>
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Style DNA detail + subject injection modal */}
            {selected && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={selected.name}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
                    onClick={() => setSelected(null)}
                    data-testid="style-dna-modal"
                >
                    <div
                        className="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-stroke bg-surface shadow-2xl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="relative overflow-hidden border-b border-hairline">
                            <StyleThumbnail style={selected} banner />
                            <button
                                type="button"
                                onClick={() => setSelected(null)}
                                aria-label={__('Close')}
                                className="absolute top-3 right-3 grid size-8 place-items-center rounded-full bg-black/60 text-white backdrop-blur-xs hover:bg-black/80"
                            >
                                <X className="size-4" />
                            </button>
                        </div>

                        <div className="grid min-h-0 flex-1 gap-4 overflow-y-auto p-5">
                            <div className="grid gap-1">
                                <div className="flex flex-wrap items-center gap-2 text-xs text-label-3">
                                    <span className="rounded-full bg-fill-1 px-2.5 py-0.5 font-medium text-label-2">{selected.category}</span>
                                    <span className="inline-flex items-center gap-1"><Film className="size-3.5" />{MEDIUM_LABELS[selected.recommended_medium] || selected.recommended_medium}</span>
                                    <span>· Format {selected.recommended_aspect}</span>
                                    <span className="inline-flex items-center gap-1"><Music className="size-3.5" />{selected.bpm_range}</span>
                                </div>
                                <h2 className="text-lg font-semibold text-label-1">{selected.name}</h2>
                                <p className="text-sm text-label-2">{selected.tagline}</p>
                            </div>

                            <div className="grid gap-2 rounded-xl border border-hairline bg-fill-1/50 p-3.5">
                                <p className="text-xs font-semibold text-label-1">ADN artistique injecté dans votre sujet</p>
                                <dl className="grid gap-2 text-xs">
                                    {dnaFields.map(([label, value]) => (
                                        <div key={label} className="grid gap-0.5">
                                            <dt className="font-medium text-label-2">{label}</dt>
                                            <dd className="leading-relaxed text-label-3">{value}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </div>

                            <div className="grid gap-1.5">
                                <label htmlFor="style-intention" className="text-xs font-medium text-label-1">
                                    Votre sujet ou intention (optionnel — modifiable ensuite dans le chat)
                                </label>
                                <textarea
                                    id="style-intention"
                                    rows={2}
                                    value={intention}
                                    onChange={(e) => setIntention(e.target.value)}
                                    placeholder="Ex. Présenter notre nouvel outil de validation des notes de frais en 20 secondes…"
                                    data-testid="style-intention-input"
                                    className="w-full resize-none rounded-xl border border-stroke bg-surface px-3.5 py-2.5 text-sm text-label-1 placeholder:text-label-4 focus:border-primary focus:outline-none"
                                />
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center justify-end gap-2 border-t border-hairline bg-fill-1/30 px-5 py-3">
                            <Button type="button" variant="outline" size="sm" onClick={() => setSelected(null)}>
                                Fermer
                            </Button>
                            {allowDirectSend && intention.trim() !== '' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => handleLaunch(selected, intention, false)}
                                >
                                    Remplir le message
                                </Button>
                            )}
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => handleLaunch(selected, intention, allowDirectSend && intention.trim() !== '')}
                                data-testid="style-launch-btn"
                            >
                                {allowDirectSend && intention.trim() !== '' ? (
                                    <><Send className="size-3.5" />Lancer dans ce style</>
                                ) : (
                                    <><Sparkles className="size-3.5" />{actionLabel}</>
                                )}
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
